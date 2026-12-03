<?php

declare(strict_types=1);

// Concurrency worker: places an order through the same path the API uses (idempotency + order service).
// argv: userId addressId paymentMethod idempotencyKey [startAtMicrotime]
// Uses MANASFRESH_PRIVATE_DIR (from the parent test) to find the database config.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/includes/bootstrap.php';
restore_exception_handler();

use ManasFresh\Core\ApiException;
use ManasFresh\Services\IdempotencyService;
use ManasFresh\Services\OrderService;

[$_, $userId, $addressId, $method, $key] = $argv + [null, null, null, null, null];
$startAt = isset($argv[5]) ? (float) $argv[5] : 0.0;
while ($startAt > 0 && microtime(true) < $startAt) {
    usleep(500);
}
$body = ['address_id' => (int) $addressId, 'payment_method' => $method];
$keyHash = IdempotencyService::validateKey($key);
try {
    $r = IdempotencyService::run((int) $userId, 'place_order', $keyHash, IdempotencyService::requestHash('place_order', $body), static function () use ($userId, $body, $keyHash): array {
        $o = OrderService::place((int) $userId, $body, $keyHash);
        return ['status' => 201, 'message' => 'Order placed.', 'data' => $o, 'resource_type' => 'order', 'resource_id' => $o['id']];
    });
    echo json_encode(['ok' => true, 'status' => $r['status'], 'order_id' => $r['data']['id'], 'replayed' => $r['replayed']]);
} catch (ApiException $e) {
    echo json_encode(['ok' => false, 'status' => $e->status, 'code' => $e->errorCode]);
}
