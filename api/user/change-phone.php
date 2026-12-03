<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Auth;
use ManasFresh\Core\Phone;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Http\AuthResponder;
use ManasFresh\Services\FirebaseVerifier;
use ManasFresh\Services\OtpService;
use ManasFresh\Services\UserService;

// POST {challenge_id, phone, otp} (challenge from request-otp purpose=change_phone) or {firebase_id_token}.
// All existing tokens are revoked; the caller receives a fresh credential of the same kind.
Api::run(['POST'], Auth::USER, static function (ApiContext $ctx): ApiResult {
    $d = Validator::make($ctx->body)->only(['challenge_id', 'phone', 'otp', 'firebase_id_token', 'device_name'])
        ->string('challenge_id', false, 64, 64, '/^[a-f0-9]{64}$/', 'Challenge')
        ->string('phone', false, 32, 6, null, 'Phone')
        ->string('otp', false, 6, 6, '/^\d{6}$/', 'OTP')
        ->string('firebase_id_token', false, 4096, 20, null, 'Firebase token')
        ->string('device_name', false, 150, 0, null, 'Device name')
        ->validated();
    $userId = $ctx->userId();
    if ($d['firebase_id_token'] !== null) {
        $newPhone = FirebaseVerifier::verify($d['firebase_id_token'])['phone'];
    } elseif ($d['challenge_id'] !== null && $d['phone'] !== null && $d['otp'] !== null) {
        OtpService::verify($d['challenge_id'], $d['phone'], $d['otp'], ['change_phone'], $userId);
        $newPhone = (string) Phone::normalize($d['phone']);
    } else {
        throw ApiException::validation(['otp' => 'Verify the new phone number with an OTP.']);
    }
    if ($newPhone === $ctx->user()['phone']) {
        throw ApiException::validation(['phone' => 'This is already your phone number.']);
    }
    $user = UserService::changePhone($userId, $newPhone);
    $credential = AuthResponder::issue($user, $ctx->via() === 'session' ? 'web' : 'app', $d['device_name']);
    return new ApiResult($credential, 'Phone number updated. Other devices have been signed out.');
});
