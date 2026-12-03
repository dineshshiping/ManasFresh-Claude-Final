<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Phone;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Http\AuthResponder;
use ManasFresh\Services\OtpService;
use ManasFresh\Services\UserService;

// POST {challenge_id, phone, otp, client?: web|app, device_name?} → session (web) or bearer token (app).
Api::run(['POST'], Auth::PUBLIC, static function (ApiContext $ctx): ApiResult {
    $d = Validator::make($ctx->body)->only(['challenge_id', 'phone', 'otp', 'client', 'device_name'])
        ->string('challenge_id', true, 64, 64, '/^[a-f0-9]{64}$/', 'Challenge')
        ->string('phone', true, 32, 6, null, 'Phone')
        ->string('otp', true, 6, 6, '/^\d{6}$/', 'OTP')
        ->enum('client', ['web', 'app'], false, 'app', 'Client')
        ->string('device_name', false, 150, 0, null, 'Device name')
        ->validated();
    if ($d['client'] === 'web') {
        AuthResponder::assertWebCsrf();
    }
    OtpService::verify($d['challenge_id'], $d['phone'], $d['otp'], ['login', 'register']);
    $user = UserService::findOrCreateByPhone((string) Phone::normalize($d['phone']));
    return new ApiResult(AuthResponder::issue($user, $d['client'], $d['device_name']), 'Signed in successfully.');
});
