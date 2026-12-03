<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\TokenService;
use ManasFresh\Services\UserService;

// GET → profile; PATCH {name?, email?} → update. Phone changes use change-phone.php.
Api::run(['GET', 'PATCH'], Auth::USER, static function (ApiContext $ctx): ApiResult {
    Api::allowQuery($ctx->query, []);
    if ($ctx->method === 'PATCH') {
        $u = UserService::updateProfile($ctx->userId(), $ctx->body);
        return new ApiResult(UserService::present($u), 'Profile updated.');
    }
    $data = UserService::present($ctx->user());
    $data['active_devices'] = TokenService::activeCount($ctx->userId());
    return new ApiResult($data);
});
