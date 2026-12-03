<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\OrderService;

// POST {address_id, payment_method?} or {pincode, state?, payment_method?} → authoritative quote.
Api::run(['POST'], Auth::USER, static function (ApiContext $ctx): ApiResult {
    return new ApiResult(OrderService::quote($ctx->userId(), $ctx->body), 'Quote calculated.');
});
