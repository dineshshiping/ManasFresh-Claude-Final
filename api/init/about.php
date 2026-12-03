<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\ContentService;

// GET → About Us content (sanitized HTML).
Api::run(['GET'], Auth::PUBLIC, static function (ApiContext $ctx): ApiResult {
    Api::allowQuery($ctx->query, []);
    return new ApiResult(ContentService::about());
});
