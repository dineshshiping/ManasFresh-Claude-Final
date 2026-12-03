<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Auth;
use ManasFresh\Core\Request;
use ManasFresh\Core\Time;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\OtpService;

// POST {phone, purpose} → OTP challenge. Public + rate limited (phone and trusted client IP).
// purpose=change_phone additionally requires an authenticated customer (the challenge is bound to them).
Api::run(['POST'], Auth::PUBLIC, static function (ApiContext $ctx): ApiResult {
    $d = Validator::make($ctx->body)->only(['phone', 'purpose'])
        ->string('phone', true, 32, 6, null, 'Phone')
        ->enum('purpose', OtpService::PURPOSES, false, 'login', 'Purpose')
        ->validated();
    $userId = null;
    if ($d['purpose'] === 'change_phone') {
        $actor = Auth::resolve(Auth::USER);
        if ($actor !== null && $actor['via'] === 'session') {
            \ManasFresh\Core\Csrf::require();
        }
        $userId = (int) $actor['user']['id'];
    }
    $r = OtpService::request($d['phone'], $d['purpose'], $userId, Request::clientIp());
    return new ApiResult([
        'challenge_id' => $r['challenge_id'],
        'expires_at' => Time::iso($r['expires_at']),
        'resend_after_seconds' => $r['resend_after_seconds'],
    ], 'If the number is valid, an OTP has been sent.');
});
