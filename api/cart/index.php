<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\CartService;

Api::run(['GET'], Auth::USER, static function (ApiContext $ctx): ApiResult {
    Api::allowQuery($ctx->query, []);
    return new ApiResult(CartService::get($ctx->userId()));
});
