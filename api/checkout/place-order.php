<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\OrderService;

// POST {address_id, payment_method, notes?} with header Idempotency-Key.
// Replaying the same key + same body returns the original order; a different body → 409.
Api::run(['POST'], Auth::USER, static function (ApiContext $ctx): ApiResult {
    $order = OrderService::place($ctx->userId(), $ctx->body, (string) $ctx->idempotencyKeyHash);
    return new ApiResult($order, 'Order placed.', 201, 'order', $order['id']);
}, ['idempotent' => 'place_order']);
