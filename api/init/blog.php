<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Auth;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\ContentService;

// GET ?id= → published post detail.
Api::run(['GET'], Auth::PUBLIC, static function (ApiContext $ctx): ApiResult {
    Api::allowQuery($ctx->query, ['id']);
    $post = ContentService::publishedBlog($ctx->queryId());
    if ($post === null) {
        throw ApiException::notFound('Post not found.', 'BLOG_NOT_FOUND');
    }
    return new ApiResult(ContentService::presentBlog($post, true));
});
