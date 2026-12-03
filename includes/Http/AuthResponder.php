<?php

declare(strict_types=1);

namespace ManasFresh\Http;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Auth;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Request;
use ManasFresh\Core\Session;
use ManasFresh\Core\Time;
use ManasFresh\Services\TokenService;
use ManasFresh\Services\UserService;

/**
 * Issues the right credential after a successful phone verification:
 *   client = "web" → cookie session (requires the page's CSRF token) + new CSRF token
 *   client = "app" → bearer access token (returned once)
 */
final class AuthResponder
{
    public static function clientType(array $body): string
    {
        $c = $body['client'] ?? 'app';
        if (!in_array($c, ['web', 'app'], true)) {
            throw ApiException::validation(['client' => 'Client must be "web" or "app".']);
        }
        return $c;
    }

    /** For web logins the pre-login session (created when the page rendered) must carry a valid CSRF token. */
    public static function assertWebCsrf(): void
    {
        Session::start(Session::CUSTOMER);
        Csrf::require();
    }

    public static function issue(array $user, string $client, ?string $deviceName): array
    {
        UserService::assertActive($user);
        UserService::recordLogin((int) $user['id'], Request::clientIp());
        $user = UserService::find((int) $user['id']);
        if ($client === 'web') {
            Auth::loginSession($user);
            return ['user' => UserService::present($user), 'csrf_token' => Csrf::token(), 'auth' => 'session'];
        }
        $t = TokenService::issue((int) $user['id'], $deviceName);
        return [
            'user' => UserService::present($user),
            'auth' => 'bearer',
            'access_token' => $t['token'],
            'token_type' => 'Bearer',
            'expires_at' => Time::iso($t['expires_at']),
        ];
    }

    public static function deviceName(array $body): ?string
    {
        $d = $body['device_name'] ?? null;
        if ($d !== null && (!is_string($d) || mb_strlen($d) > 150)) {
            throw ApiException::validation(['device_name' => 'Device name must be at most 150 characters.']);
        }
        return $d;
    }
}
