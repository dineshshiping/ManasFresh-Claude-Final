<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Session;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\TokenService;

// POST: revokes the current bearer token, or ends the cookie session (CSRF required for sessions).
Api::run(['POST'], Auth::USER, static function (ApiContext $ctx): ApiResult {
    if ($ctx->via() === 'bearer') {
        TokenService::revoke((int) $ctx->actor['token_id']);
    } else {
        Session::destroy();
    }
    return new ApiResult(['logged_out' => true], 'Signed out.');
});
