<?php
declare(strict_types=1);

require_once __DIR__ . '/../../src/db.php';

header('Content-Type: application/json');

$pdo = db();

function respond(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function getRequestBody(): array
{
    $input = json_decode(file_get_contents('php://input'), true);
    return is_array($input) ? $input : [];
}

function validateProduct(array $data): array
{
    $errors = [];

    // name
    if (!isset($data['name']) || trim($data['name']) === '') {
        $errors['name'] = 'required';
    } elseif (strlen(trim($data['name'])) > 100) {
        $errors['name'] = 'must be 1-100 chars';
    }

    // price
    if (!isset($data['price']) || !is_numeric($data['price'])) {
        $errors['price'] = 'required';
    } elseif ((float)$data['price'] < 0) {
        $errors['price'] = 'must be >= 0';
    }

    // stock
    if (!isset($data['stock'])) {
        $data['stock'] = 0;
    }

    if (filter_var($data['stock'], FILTER_VALIDATE_INT) === false && $data['stock'] != 0) {
        $errors['stock'] = 'must be integer';
    } elseif ((int)$data['stock'] < 0) {
        $errors['stock'] = 'must be >= 0';
    }

    return [$errors, $data];
}

$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {

    case 'GET':

        if (isset($_GET['id'])) {

            $stmt = $pdo->prepare(
                'SELECT * FROM products WHERE id = ?'
            );
            $stmt->execute([$_GET['id']]);

            $product = $stmt->fetch();

            if (!$product) {
                respond(404, ['error' => 'not found']);
            }

            respond(200, $product);
        }

        $stmt = $pdo->query(
            'SELECT * FROM products ORDER BY id'
        );

        respond(200, $stmt->fetchAll());

    case 'POST':

        $data = getRequestBody();

        [$errors, $data] = validateProduct($data);

        if (!empty($errors)) {
            respond(422, [
                'error' => 'validation',
                'fields' => $errors
            ]);
        }

        $stmt = $pdo->prepare(
            'INSERT INTO products (name, price, stock)
             VALUES (?, ?, ?)'
        );

        $stmt->execute([
            trim($data['name']),
            $data['price'],
            $data['stock']
        ]);

        $id = (int)$pdo->lastInsertId();

        respond(201, [
            'id' => $id,
            'name' => trim($data['name']),
            'price' => (float)$data['price'],
            'stock' => (int)$data['stock']
        ]);

    case 'PUT':

        if (!isset($_GET['id'])) {
            respond(404, ['error' => 'not found']);
        }

        $id = (int)$_GET['id'];

        $check = $pdo->prepare(
            'SELECT * FROM products WHERE id = ?'
        );
        $check->execute([$id]);

        if (!$check->fetch()) {
            respond(404, ['error' => 'not found']);
        }

        $data = getRequestBody();

        [$errors, $data] = validateProduct($data);

        if (!empty($errors)) {
            respond(422, [
                'error' => 'validation',
                'fields' => $errors
            ]);
        }

        $stmt = $pdo->prepare(
            'UPDATE products
             SET name = ?, price = ?, stock = ?
             WHERE id = ?'
        );

        $stmt->execute([
            trim($data['name']),
            $data['price'],
            $data['stock'],
            $id
        ]);

        $stmt = $pdo->prepare(
            'SELECT * FROM products WHERE id = ?'
        );

        $stmt->execute([$id]);

        respond(200, $stmt->fetch());

    case 'DELETE':

        if (!isset($_GET['id'])) {
            respond(404, ['error' => 'not found']);
        }

        $id = (int)$_GET['id'];

        $stmt = $pdo->prepare(
            'SELECT id FROM products WHERE id = ?'
        );

        $stmt->execute([$id]);

        if (!$stmt->fetch()) {
            respond(404, ['error' => 'not found']);
        }

        $stmt = $pdo->prepare(
            'DELETE FROM products WHERE id = ?'
        );

        $stmt->execute([$id]);

        respond(200, ['deleted' => true]);

    default:

        respond(405, ['error' => 'method not allowed']);
}
