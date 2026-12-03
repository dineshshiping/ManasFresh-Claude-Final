<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\CatalogService;
use ManasFresh\Services\ContentService;

// GET → hero slides, categories and featured products.
Api::run(['GET'], Auth::PUBLIC, static function (ApiContext $ctx): ApiResult {
    Api::allowQuery($ctx->query, []);
    return new ApiResult([
        'slides' => ContentService::activeSlides(),
        'categories' => CatalogService::activeCategories(),
        'featured_products' => CatalogService::featured(8),
    ]);
});
