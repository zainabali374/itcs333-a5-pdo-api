<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

// ---------- helpers ----------
function respond(int $status, $data): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
} 

function normalize(array $row): array
{
    $row['id'] = (int)$row['id'];
    $row['price'] = (float)$row['price'];
    $row['stock'] = (int)$row['stock'];
    return $row;
}

function find_product(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM products WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? normalize($row) : null;
}

/** Returns [cleanedValues, errors]. $current = existing row for PUT (partial merge). */
function validate(array $in, ?array $current = null): array
{
    $errors = [];
    $out = [];

    // name
    $name = array_key_exists('name', $in) ? $in['name'] : ($current['name'] ?? null);
    if (!is_string($name) || trim($name) === '') {
        $errors['name'] = 'required, 1-100 characters';
    } elseif (mb_strlen(trim($name)) > 100) {
        $errors['name'] = 'must be at most 100 characters';
    } else {
        $out['name'] = trim($name);
    }

    // price
    $price = array_key_exists('price', $in) ? $in['price'] : ($current['price'] ?? null);
    if ($price === null || is_bool($price) || !is_numeric($price)
        || !is_finite((float)$price) || (float)$price < 0) {
        $errors['price'] = 'required, number >= 0';
    } else {
        $out['price'] = (float)$price;
    }

    // stock (optional, default 0)
    if (array_key_exists('stock', $in)) {
        $stock = $in['stock'];
    } else {
        $stock = $current['stock'] ?? 0;
    }
    if (is_string($stock) && preg_match('/^\d+$/', $stock)) {
        $stock = (int)$stock;
    }
    if (!is_int($stock) || $stock < 0) {
        $errors['stock'] = 'optional, integer >= 0';
    } else {
        $out['stock'] = $stock;
    }

    return [$out, $errors];
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw === false ? '' : $raw, true);
    if (!is_array($data) || array_is_list($data) && $data !== []) {
        respond(422, ['error' => 'validation', 'fields' => ['body' => 'valid JSON object required']]);
    }
    return $data;
}

// ---------- bootstrap ----------
require_once __DIR__ . '/../../src/db.php';

try {
    $pdo = db();
} catch (Throwable $e) {
    error_log($e->getMessage());
    respond(500, ['error' => 'server error']);
}
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// ---------- routing ----------
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$hasId = isset($_GET['id']);
$id = null;
if ($hasId) {
    $raw = $_GET['id'];
    // anything that is not a plain positive integer cannot exist -> 404 (never reaches SQL)
    if (!is_string($raw) || !preg_match('/^[1-9]\d{0,17}$/', $raw)) {
        respond(404, ['error' => 'not found']);
    }
    $id = (int)$raw;
}

try {
    switch ($method) {
        case 'GET':
            if ($hasId) {
                $row = find_product($pdo, $id);
                $row ? respond(200, $row) : respond(404, ['error' => 'not found']);
            }
            $rows = $pdo->query('SELECT * FROM products ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
            respond(200, array_map('normalize', $rows));

        case 'POST':
            [$data, $errors] = validate(read_json_body());
            if ($errors) {
                respond(422, ['error' => 'validation', 'fields' => $errors]);
            }
            $stmt = $pdo->prepare('INSERT INTO products (name, price, stock) VALUES (:name, :price, :stock)');
            $stmt->execute([':name' => $data['name'], ':price' => $data['price'], ':stock' => $data['stock']]);
            $newId = (int)$pdo->lastInsertId();
            respond(201, find_product($pdo, $newId) ?? ['id' => $newId] + $data);

        case 'PUT':
            if (!$hasId) {
                respond(404, ['error' => 'not found']);
            }
            $current = find_product($pdo, $id);
            if (!$current) {
                respond(404, ['error' => 'not found']);
            }
            [$data, $errors] = validate(read_json_body(), $current);
            if ($errors) {
                respond(422, ['error' => 'validation', 'fields' => $errors]);
            }
            $stmt = $pdo->prepare('UPDATE products SET name = :name, price = :price, stock = :stock WHERE id = :id');
            $stmt->execute([':name' => $data['name'], ':price' => $data['price'], ':stock' => $data['stock'], ':id' => $id]);
            respond(200, find_product($pdo, $id));

        case 'DELETE':
            if (!$hasId) {
                respond(404, ['error' => 'not found']);
            }
            $stmt = $pdo->prepare('DELETE FROM products WHERE id = :id');
            $stmt->execute([':id' => $id]);
            $stmt->rowCount() > 0
                ? respond(200, ['deleted' => true])
                : respond(404, ['error' => 'not found']);

        default:
            header('Allow: GET, POST, PUT, DELETE');
            respond(405, ['error' => 'method not allowed']);
    }
} catch (PDOException $e) {
    error_log($e->getMessage());
    respond(500, ['error' => 'server error']);
}
