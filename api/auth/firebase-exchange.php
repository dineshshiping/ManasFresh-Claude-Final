<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Http\AuthResponder;
use ManasFresh\Services\FirebaseVerifier;
use ManasFresh\Services\UserService;

// POST {id_token, client?, device_name?}: the phone comes ONLY from the verified token's phone_number claim.
Api::run(['POST'], Auth::PUBLIC, static function (ApiContext $ctx): ApiResult {
    $d = Validator::make($ctx->body)->only(['id_token', 'client', 'device_name'])
        ->string('id_token', true, 4096, 20, null, 'ID token')
        ->enum('client', ['web', 'app'], false, 'app', 'Client')
        ->string('device_name', false, 150, 0, null, 'Device name')
        ->validated();
    if ($d['client'] === 'web') {
        AuthResponder::assertWebCsrf();
    }
    $verified = FirebaseVerifier::verify($d['id_token']);
    $user = UserService::findOrCreateByPhone($verified['phone']);
    return new ApiResult(AuthResponder::issue($user, $d['client'], $d['device_name']), 'Signed in successfully.');
});
