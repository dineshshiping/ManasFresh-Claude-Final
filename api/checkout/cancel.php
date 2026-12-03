<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\OrderService;

// POST {order_id, reason?} with Idempotency-Key. Restores stock and refunds wallet/prepaid payments exactly once.
Api::run(['POST'], Auth::USER, static function (ApiContext $ctx): ApiResult {
    $d = Validator::make($ctx->body)->only(['order_id', 'reason'])
        ->int('order_id', true, 1, PHP_INT_MAX, 'Order')
        ->string('reason', false, 500, 0, null, 'Reason')
        ->validated();
    $order = OrderService::cancel($d['order_id'], $ctx->userId(), null, (string) $d['reason']);
    return new ApiResult($order, 'Order cancelled.', 200, 'order', $d['order_id']);
}, ['idempotent' => 'cancel_order']);
