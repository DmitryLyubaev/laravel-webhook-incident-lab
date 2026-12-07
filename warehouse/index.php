<?php

declare(strict_types=1);

function warehouseConnection(): PDO
{
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        getenv('DB_HOST'),
        getenv('DB_PORT'),
        getenv('DB_DATABASE'),
    );

    return new PDO($dsn, getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function respond(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_THROW_ON_ERROR);
    exit;
}

function validOrder(mixed $order): bool
{
    $identifier = '/\A[A-Z0-9][A-Z0-9-]{0,63}\z/';

    return is_array($order)
        && count($order) === 4
        && is_string($order['order_id'] ?? null) && preg_match($identifier, $order['order_id']) === 1
        && is_string($order['sku'] ?? null) && preg_match($identifier, $order['sku']) === 1
        && is_int($order['quantity'] ?? null) && $order['quantity'] >= 1 && $order['quantity'] <= 10000
        && is_int($order['total_cents'] ?? null) && $order['total_cents'] >= 0 && $order['total_cents'] <= 99999999;
}

function applyDelivery(PDO $database, array $order, string $key): int
{
    $orderId = $order['order_id'];

    // Lock one row per order before checking faults or the delivery record.
    $lock = $database->prepare(
        'INSERT INTO faults (order_id) VALUES (?) ON DUPLICATE KEY UPDATE order_id = VALUES(order_id)',
    );
    $lock->execute([$orderId]);

    $faults = $database->prepare(
        'SELECT failures_remaining, lost_acknowledgements_remaining FROM faults WHERE order_id = ?',
    );
    $faults->execute([$orderId]);
    $fault = $faults->fetch();

    if ($fault['failures_remaining'] > 0) {
        $failure = $database->prepare('UPDATE faults SET failures_remaining = failures_remaining - 1 WHERE order_id = ?');
        $failure->execute([$orderId]);

        return 503;
    }

    $lookup = $database->prepare('SELECT delivery_key, sku, quantity, total_cents FROM orders WHERE order_id = ?');
    $lookup->execute([$orderId]);
    $stored = $lookup->fetch();
    $status = 200;

    if ($stored === false) {
        $insert = $database->prepare('INSERT INTO orders (order_id, delivery_key, sku, quantity, total_cents) VALUES (?, ?, ?, ?, ?)');

        try {
            $insert->execute([$orderId, $key, $order['sku'], $order['quantity'], $order['total_cents']]);
        } catch (PDOException $exception) {
            if (($exception->errorInfo[1] ?? null) !== 1062) {
                throw $exception;
            }

            // A different order already claimed this delivery key.
            return 409;
        }

        $status = 201;
    } elseif ($stored['delivery_key'] !== $key
        || $stored['sku'] !== $order['sku']
        || (int) $stored['quantity'] !== $order['quantity']
        || (int) $stored['total_cents'] !== $order['total_cents']) {
        return 409;
    }

    if ($fault['lost_acknowledgements_remaining'] > 0) {
        $acknowledgement = $database->prepare(
            'UPDATE faults SET lost_acknowledgements_remaining = lost_acknowledgements_remaining - 1 WHERE order_id = ?',
        );
        $acknowledgement->execute([$orderId]);

        // Commit the delivery and the consumed fault before reporting failure.
        return 503;
    }

    return $status;
}

function deliver(PDO $database, array $order, string $key): int
{
    $database->beginTransaction();

    try {
        $status = applyDelivery($database, $order, $key);
        $database->commit();

        return $status;
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }

        throw $exception;
    }
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

try {
    if ($path === '/health' && $method === 'GET') {
        $database = warehouseConnection();
        $database->query('SELECT 1 FROM orders LIMIT 0');
        $database->query('SELECT 1 FROM faults LIMIT 0');
        respond(200, ['status' => 'ok']);
    }

    if ($path !== '/deliveries') {
        respond(404, ['error' => 'not_found']);
    }

    if ($method !== 'POST') {
        header('Allow: POST');
        respond(405, ['error' => 'method_not_allowed']);
    }

    $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
    if (preg_match('/\A[0-9a-f]{64}\z/', $key) !== 1) {
        respond(400, ['error' => 'invalid_idempotency_key']);
    }

    try {
        $order = json_decode(file_get_contents('php://input'), true, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        respond(400, ['error' => 'invalid_json']);
    }

    if (!validOrder($order)) {
        respond(422, ['error' => 'invalid_order']);
    }

    $status = deliver(warehouseConnection(), $order, $key);
    respond($status, match ($status) {
        200 => ['status' => 'duplicate'],
        201 => ['status' => 'accepted'],
        409 => ['error' => 'idempotency_conflict'],
        503 => ['error' => 'warehouse_unavailable'],
    });
} catch (PDOException $exception) {
    error_log('Warehouse database error ' . $exception->getCode());
    respond(503, ['error' => 'warehouse_unavailable']);
}
