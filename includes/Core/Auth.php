<?php

declare(strict_types=1);

namespace ManasFresh\Core;

use ManasFresh\Services\TokenService;
use ManasFresh\Services\UserService;

/**
 * Resolves the authenticated customer for API requests (cookie session or Bearer token)
 * and for server-rendered customer pages. Ownership and active status are verified per request.
 */
final class Auth
{
    public const PUBLIC = 'public';
    public const USER = 'user';           // session (+CSRF on mutations) or bearer
    public const BEARER = 'bearer';       // bearer only

    /**
     * @return array{user:array,via:string,token_id:?int}|null
     */
    public static function resolve(string $mode): ?array
    {
        if ($mode === self::PUBLIC) {
            return null; // public endpoints ignore credentials entirely
        }
        $bearer = Request::bearerToken();
        if ($bearer === '') {
            throw ApiException::unauthorized('The access token is malformed.', 'TOKEN_INVALID');
        }
        $sessionUserId = null;
        if (Session::cookiePresent(Session::CUSTOMER)) {
            Session::start(Session::CUSTOMER);
            $sessionUserId = isset($_SESSION['customer_id']) ? (int) $_SESSION['customer_id'] : null;
        }

        $tokenRow = null;
        if ($bearer !== null) {
            $tokenRow = TokenService::validate($bearer);
            if ($tokenRow === null) {
                throw ApiException::unauthorized('Your session has expired. Please sign in again.', 'TOKEN_INVALID');
            }
        }
        if ($tokenRow !== null && $sessionUserId !== null && (int) $tokenRow['user_id'] !== $sessionUserId) {
            throw ApiException::unauthorized('Conflicting credentials were sent. Sign out and sign in again.', 'AUTH_CONFLICT');
        }

        if ($mode === self::PUBLIC) {
            return null;
        }
        if ($mode === self::BEARER && $tokenRow === null) {
            throw ApiException::unauthorized('A bearer token is required.', 'TOKEN_REQUIRED');
        }

        $userId = $tokenRow !== null ? (int) $tokenRow['user_id'] : $sessionUserId;
        if ($userId === null) {
            throw ApiException::unauthorized();
        }
        $user = UserService::find($userId);
        if ($user === null) {
            if ($tokenRow === null) {
                Session::forget('customer_id');
            }
            throw ApiException::unauthorized();
        }
        if ($user['status'] !== 'active') {
            throw ApiException::forbidden('This account is not active. Please contact support.', 'ACCOUNT_DISABLED');
        }
        return [
            'user' => $user,
            'via' => $tokenRow !== null ? 'bearer' : 'session',
            'token_id' => $tokenRow !== null ? (int) $tokenRow['token_id'] : null,
        ];
    }

    /** Logs a customer into the cookie session (web storefront). */
    public static function loginSession(array $user): void
    {
        Session::start(Session::CUSTOMER);
        Session::regenerate();
        $_SESSION['customer_id'] = (int) $user['id'];
        $_SESSION['customer_login_at'] = time();
    }

    /** Current customer for server-rendered pages, or null. */
    public static function sessionCustomer(): ?array
    {
        Session::start(Session::CUSTOMER);
        $id = $_SESSION['customer_id'] ?? null;
        if ($id === null) {
            return null;
        }
        try {
            $user = UserService::find((int) $id);
        } catch (\Throwable) {
            return null;
        }
        if ($user === null || $user['status'] !== 'active') {
            unset($_SESSION['customer_id']);
            return null;
        }
        return $user;
    }
}
