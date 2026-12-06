<?php
declare(strict_types=1);

require_once __DIR__ . '/../../src/db.php';

header('Content-Type: application/json; charset=utf-8');

function respond(int $status, $data): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function not_found(): void
{
    respond(404, ['error' => 'not found']);
}

function validation_error(array $fields): void
{
    respond(422, ['error' => 'validation', 'fields' => $fields]);
}

/** Get the PDO instance from src/db.php (tries common names). */
function get_connection(): PDO
{
    foreach (['db', 'get_db', 'getDb', 'get_pdo', 'getPDO', 'pdo', 'db_connect', 'connect'] as $fn) {
        if (function_exists($fn)) {
            $c = $fn();
            if ($c instanceof PDO) {
                return $c;
            }
        }
    }
    foreach (['pdo', 'db', 'conn'] as $var) {
        if (isset($GLOBALS[$var]) && $GLOBALS[$var] instanceof PDO) {
            return $GLOBALS[$var];
        }
    }
    throw new RuntimeException('No PDO connection available from src/db.php');
}

function normalize(array $row): array
{
    $row['id'] = (int) $row['id'];
    $row['price'] = (float) $row['price'];
    $row['stock'] = (int) $row['stock'];
    return $row;
}

/** null = no id given; 0 = invalid id (treated as not found). */
function parse_id(): ?int
{
    if (!isset($_GET['id'])) {
        return null;
    }
    $raw = $_GET['id'];
    if (!is_string($raw) || !preg_match('/^[0-9]{1,18}$/', $raw)) {
        return 0;
    }
    return (int) $raw;
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        validation_error(['body' => 'JSON body required']);
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || $data === [] || array_is_list($data)) {
        validation_error(['body' => 'invalid JSON object']);
    }
    return $data;
}

/** $requireAll = true for POST (name & price required). */
function validate(array $in, bool $requireAll): array
{
    $clean = [];
    $errors = [];

    if (array_key_exists('name', $in)) {
        $name = $in['name'];
        if (!is_string($name) || trim($name) === '') {
            $errors['name'] = 'name is required (1-100 characters)';
        } elseif (mb_strlen(trim($name)) > 100) {
            $errors['name'] = 'name must be at most 100 characters';
        } else {
            $clean['name'] = trim($name);
        }
    } elseif ($requireAll) {
        $errors['name'] = 'name is required';
    }

    if (array_key_exists('price', $in)) {
        $price = $in['price'];
        if (is_string($price) && preg_match('/^\s*[0-9]+(\.[0-9]+)?\s*$/', $price)) {
            $price = (float) $price;
        }
        if (!(is_int($price) || is_float($price)) || !is_finite((float) $price)) {
            $errors['price'] = 'price must be a number';
        } elseif ($price < 0) {
            $errors['price'] = 'price must be >= 0';
        } else {
            $clean['price'] = (float) $price;
        }
    } elseif ($requireAll) {
        $errors['price'] = 'price is required';
    }

    if (array_key_exists('stock', $in)) {
        $stock = $in['stock'];
        if (is_string($stock) && preg_match('/^[0-9]{1,15}$/', $stock)) {
            $stock = (int) $stock;
        } elseif (is_float($stock) && floor($stock) === $stock && abs($stock) < 1e15) {
            $stock = (int) $stock;
        }
        if (!is_int($stock)) {
            $errors['stock'] = 'stock must be an integer';
        } elseif ($stock < 0) {
            $errors['stock'] = 'stock must be >= 0';
        } else {
            $clean['stock'] = $stock;
        }
    } elseif ($requireAll) {
        $clean['stock'] = 0;
    }

    return [$clean, $errors];
}

function find_product(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT id, name, price, stock FROM products WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? normalize($row) : null;
}

try {
    $pdo = get_connection();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $id = parse_id();

    switch ($method) {
        case 'GET':
            if ($id === null) {
                $rows = $pdo->query('SELECT id, name, price, stock FROM products ORDER BY id')
                            ->fetchAll(PDO::FETCH_ASSOC);
                respond(200, array_map('normalize', $rows));
            }
            $product = $id > 0 ? find_product($pdo, $id) : null;
            if ($product === null) {
                not_found();
            }
            respond(200, $product);
            break;

        case 'POST':
            $body = read_json_body();
            [$clean, $errors] = validate($body, true);
            if ($errors) {
                validation_error($errors);
            }
            $stmt = $pdo->prepare(
                'INSERT INTO products (name, price, stock) VALUES (:name, :price, :stock)'
            );
            $stmt->execute([
                ':name'  => $clean['name'],
                ':price' => $clean['price'],
                ':stock' => $clean['stock'],
            ]);
            $newId = (int) $pdo->lastInsertId();
            $product = find_product($pdo, $newId)
                ?? ['id' => $newId, 'name' => $clean['name'], 'price' => $clean['price'], 'stock' => $clean['stock']];
            respond(201, $product);
            break;

        case 'PUT':
            if ($id === null || $id <= 0) {
                not_found();
            }
            $existing = find_product($pdo, $id);
            if ($existing === null) {
                not_found();
            }
            $body = read_json_body();
            [$clean, $errors] = validate($body, false);
            if ($errors) {
                validation_error($errors);
            }
            if (!$clean) {
                validation_error(['body' => 'no valid fields supplied']);
            }
            $merged = array_merge($existing, $clean);
            $stmt = $pdo->prepare(
                'UPDATE products SET name = :name, price = :price, stock = :stock WHERE id = :id'
            );
            $stmt->execute([
                ':name'  => $merged['name'],
                ':price' => $merged['price'],
                ':stock' => $merged['stock'],
                ':id'    => $id,
            ]);
            respond(200, find_product($pdo, $id) ?? $merged);
            break;

        case 'DELETE':
            if ($id === null || $id <= 0) {
                not_found();
            }
            $stmt = $pdo->prepare('DELETE FROM products WHERE id = :id');
            $stmt->execute([':id' => $id]);
            if ($stmt->rowCount() === 0) {
                not_found();
            }
            respond(200, ['deleted' => true]);
            break;

        default:
            header('Allow: GET, POST, PUT, DELETE');
            respond(405, ['error' => 'method not allowed']);
    }
} catch (Throwable $e) {
    error_log('products.php: ' . $e->getMessage());
    respond(500, ['error' => 'server error']);
}
