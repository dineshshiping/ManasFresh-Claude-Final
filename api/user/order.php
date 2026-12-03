<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\OrderService;

// GET ?id= → owned order detail (404 for other users' orders).
Api::run(['GET'], Auth::USER, static function (ApiContext $ctx): ApiResult {
    Api::allowQuery($ctx->query, ['id']);
    return new ApiResult(OrderService::detail($ctx->queryId(), $ctx->userId()));
});
