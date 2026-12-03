<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Auth;
use ManasFresh\Core\Session;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\FirebaseVerifier;
use ManasFresh\Services\OtpService;
use ManasFresh\Services\TokenService;

// POST {challenge_id, otp} (OTP for the user's own phone, purpose=login) or {firebase_id_token}
// → revokes every token of the user and ends the current session.
Api::run(['POST'], Auth::USER, static function (ApiContext $ctx): ApiResult {
    $user = $ctx->user();
    $d = Validator::make($ctx->body)->only(['challenge_id', 'otp', 'firebase_id_token'])
        ->string('challenge_id', false, 64, 64, '/^[a-f0-9]{64}$/', 'Challenge')
        ->string('otp', false, 6, 6, '/^\d{6}$/', 'OTP')
        ->string('firebase_id_token', false, 4096, 20, null, 'Firebase token')
        ->validated();
    if ($d['firebase_id_token'] !== null) {
        $v = FirebaseVerifier::verify($d['firebase_id_token']);
        if (!hash_equals($user['phone'], $v['phone'])) {
            throw ApiException::forbidden('Re-verification must use your current phone number.', 'REAUTH_FAILED');
        }
    } elseif ($d['challenge_id'] !== null && $d['otp'] !== null) {
        OtpService::verify($d['challenge_id'], $user['phone'], $d['otp'], ['login']);
    } else {
        throw ApiException::validation(['otp' => 'Verify your phone again (OTP) to sign out of all devices.'], 'Re-verification required.');
    }
    $count = TokenService::revokeAllForUser((int) $user['id']);
    if ($ctx->via() === 'session') {
        Session::destroy();
    }
    return new ApiResult(['revoked_tokens' => $count], 'Signed out of all devices.');
});
