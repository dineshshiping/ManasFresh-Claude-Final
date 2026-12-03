<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Database;
use ManasFresh\Core\Time;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\UserService;

// GET with Authorization: Bearer <token> → current user and token expiry.
Api::run(['GET'], Auth::BEARER, static function (ApiContext $ctx): ApiResult {
    Api::allowQuery($ctx->query, []);
    $exp = Database::value('SELECT expires_at FROM access_tokens WHERE id = ?', [(int) $ctx->actor['token_id']]);
    return new ApiResult(['user' => UserService::present($ctx->user()), 'expires_at' => Time::iso($exp)], 'Token is valid.');
});
