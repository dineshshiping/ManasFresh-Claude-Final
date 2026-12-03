<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\CatalogService;

// GET ?q=&category_id=&category=&min_price=&max_price=&featured=&in_stock=&sort=&page=&page_size=
// Search fields: name, sku, short_description. Sorts: newest, price_asc, price_desc, name_asc, popular (id tie-breaker).
Api::run(['GET'], Auth::PUBLIC, static function (ApiContext $ctx): ApiResult {
    return new ApiResult(CatalogService::listProducts(CatalogService::parseListQuery($ctx->query)));
});
