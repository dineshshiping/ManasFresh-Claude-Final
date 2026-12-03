<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Auth;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\CatalogService;

Api::run(['GET'], Auth::PUBLIC, static function (ApiContext $ctx): ApiResult {
    Api::allowQuery($ctx->query, ['id']);
    $p = CatalogService::activeProduct($ctx->queryId());
    if ($p === null) {
        throw ApiException::notFound('Product not found.', 'PRODUCT_NOT_FOUND');
    }
    CatalogService::incrementViews((int) $p['id']);
    return new ApiResult(CatalogService::presentProduct($p, true));
});
