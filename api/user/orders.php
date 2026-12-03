<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Auth;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\OrderService;

// GET ?page=&page_size=&status=
Api::run(['GET'], Auth::USER, static function (ApiContext $ctx): ApiResult {
    Api::allowQuery($ctx->query, ['page', 'page_size', 'status']);
    [$page, $size] = Api::pagination($ctx->query);
    $status = $ctx->query['status'] ?? null;
    if ($status !== null && !isset(OrderService::TRANSITIONS[$status])) {
        throw ApiException::validation(['status' => 'Unknown order status.']);
    }
    return new ApiResult(OrderService::listForUser($ctx->userId(), $page, $size, $status));
});
