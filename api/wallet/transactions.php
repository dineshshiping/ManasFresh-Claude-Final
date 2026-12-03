<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\WalletService;

// GET ?page=&page_size= → balance, ledger and recent recharge requests.
Api::run(['GET'], Auth::USER, static function (ApiContext $ctx): ApiResult {
    Api::allowQuery($ctx->query, ['page', 'page_size']);
    [$page, $size] = Api::pagination($ctx->query);
    return new ApiResult(WalletService::history($ctx->userId(), $page, $size));
});
