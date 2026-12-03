<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\ContentService;

// GET ?page=&page_size=&q= → paginated published posts.
Api::run(['GET'], Auth::PUBLIC, static function (ApiContext $ctx): ApiResult {
    return new ApiResult(ContentService::publishedBlogs(ContentService::parseBlogQuery($ctx->query)));
});
