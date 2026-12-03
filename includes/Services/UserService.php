<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Time;
use ManasFresh\Core\Validator;

final class UserService
{
    public static function find(int $id): ?array
    {
        return Database::one('SELECT * FROM users WHERE id = ?', [$id]);
    }

    /**
     * Finds the customer for a verified phone or creates one (name/email are completed later).
     * Race-safe through the unique phone index.
     */
    public static function findOrCreateByPhone(string $phone): array
    {
        $user = Database::one('SELECT * FROM users WHERE phone = ?', [$phone]);
        if ($user === null) {
            try {
                Database::insert('INSERT INTO users (phone, status) VALUES (?, ?)', [$phone, 'active']);
            } catch (\PDOException $e) {
                if (!Database::isDuplicate($e)) {
                    throw $e;
                }
            }
            $user = Database::one('SELECT * FROM users WHERE phone = ?', [$phone]);
        }
        if ($user === null) {
            throw new \RuntimeException('User could not be created.');
        }
        self::assertActive($user);
        return $user;
    }

    public static function assertActive(array $user): void
    {
        if ($user['status'] !== 'active') {
            throw ApiException::forbidden('This account is not active. Please contact support.', 'ACCOUNT_DISABLED');
        }
    }

    public static function recordLogin(int $userId, string $ip): void
    {
        Database::exec('UPDATE users SET last_login_at = UTC_TIMESTAMP(), last_login_ip = ? WHERE id = ?', [substr($ip, 0, 45), $userId]);
    }

    public static function present(array $u): array
    {
        return [
            'id' => (int) $u['id'],
            'name' => $u['name'],
            'email' => $u['email'],
            'phone' => $u['phone'],
            'wallet_balance' => Money::normalize($u['wallet_balance']),
            'status' => $u['status'],
            'profile_complete' => $u['name'] !== null && $u['name'] !== '',
            'created_at' => Time::iso($u['created_at']),
            'last_login_at' => Time::iso($u['last_login_at']),
        ];
    }

    public static function updateProfile(int $userId, array $input): array
    {
        $v = Validator::make($input)->only(['name', 'email']);
        if ($v->has('name')) {
            $v->string('name', true, 150, 2, '/^[\p{L}\p{M} .\'-]+$/u', 'Name');
        }
        if ($v->has('email')) {
            $v->email('email', false);
        }
        $data = $v->validated();
        if ($data === []) {
            throw ApiException::validation(['name' => 'Provide name and/or email to update.']);
        }
        if (array_key_exists('email', $data) && $data['email'] !== null) {
            $taken = Database::value('SELECT id FROM users WHERE email = ? AND id <> ?', [$data['email'], $userId]);
            if ($taken !== null) {
                throw ApiException::validation(['email' => 'This email is already in use.']);
            }
        }
        $sets = [];
        $params = [];
        foreach (['name', 'email'] as $f) {
            if (array_key_exists($f, $data)) {
                $sets[] = "`$f` = ?";
                $params[] = $data[$f];
            }
        }
        $params[] = $userId;
        try {
            Database::exec('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
        } catch (\PDOException $e) {
            if (Database::isDuplicate($e)) {
                throw ApiException::validation(['email' => 'This email is already in use.']);
            }
            throw $e;
        }
        return self::find($userId);
    }

    /** Changes the phone after OTP/Firebase verification and revokes every existing token. */
    public static function changePhone(int $userId, string $newPhone): array
    {
        return Database::transaction(static function () use ($userId, $newPhone): array {
            $user = Database::one('SELECT * FROM users WHERE id = ? FOR UPDATE', [$userId]);
            if ($user === null) {
                throw ApiException::notFound();
            }
            self::assertActive($user);
            $owner = Database::value('SELECT id FROM users WHERE phone = ? AND id <> ?', [$newPhone, $userId]);
            if ($owner !== null) {
                throw ApiException::conflict('PHONE_IN_USE', 'This phone number is already linked to another account.');
            }
            try {
                Database::exec('UPDATE users SET phone = ? WHERE id = ?', [$newPhone, $userId]);
            } catch (\PDOException $e) {
                if (Database::isDuplicate($e)) {
                    throw ApiException::conflict('PHONE_IN_USE', 'This phone number is already linked to another account.');
                }
                throw $e;
            }
            TokenService::revokeAllForUser($userId);
            return Database::one('SELECT * FROM users WHERE id = ?', [$userId]);
        });
    }

    // ---- Admin operations ----------------------------------------------------------------

    public static function adminList(array $filters, int $page, int $pageSize): array
    {
        $where = ['1=1'];
        $params = [];
        if (($filters['q'] ?? '') !== '') {
            $like = '%' . addcslashes((string) $filters['q'], '%_\\') . '%';
            $where[] = '(name LIKE ? OR email LIKE ? OR phone LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        if (in_array($filters['status'] ?? '', ['active', 'inactive', 'blocked'], true)) {
            $where[] = 'status = ?';
            $params[] = $filters['status'];
        }
        if (($filters['role'] ?? '') === 'admin') {
            $where[] = 'is_admin = 1';
        } elseif (($filters['role'] ?? '') === 'customer') {
            $where[] = 'is_admin = 0';
        }
        $w = implode(' AND ', $where);
        $total = (int) Database::value("SELECT COUNT(*) FROM users WHERE $w", $params);
        $params[] = $pageSize;
        $params[] = ($page - 1) * $pageSize;
        $rows = Database::all("SELECT * FROM users WHERE $w ORDER BY id DESC LIMIT ? OFFSET ?", $params);
        return [$rows, $total];
    }

    public static function setStatus(int $userId, string $status, int $adminId): array
    {
        if (!in_array($status, ['active', 'inactive', 'blocked'], true)) {
            throw ApiException::validation(['status' => 'Invalid status.']);
        }
        if ($userId === $adminId && $status !== 'active') {
            throw ApiException::unprocessable('SELF_LOCKOUT', 'You cannot deactivate your own account.');
        }
        return Database::transaction(static function () use ($userId, $status): array {
            $before = Database::one('SELECT * FROM users WHERE id = ? FOR UPDATE', [$userId]);
            if ($before === null) {
                throw ApiException::notFound('User not found.');
            }
            Database::exec('UPDATE users SET status = ? WHERE id = ?', [$status, $userId]);
            if ($status !== 'active') {
                TokenService::revokeAllForUser($userId);
            }
            return [$before, Database::one('SELECT * FROM users WHERE id = ?', [$userId])];
        });
    }

    /**
     * Account removal keeps financial history: personal data is anonymized, addresses and cart are removed,
     * tokens revoked and the account deactivated. Orders keep their legal address snapshot.
     */
    public static function anonymize(int $userId, int $adminId): array
    {
        if ($userId === $adminId) {
            throw ApiException::unprocessable('SELF_LOCKOUT', 'You cannot anonymize your own account.');
        }
        return Database::transaction(static function () use ($userId): array {
            $before = Database::one('SELECT * FROM users WHERE id = ? FOR UPDATE', [$userId]);
            if ($before === null) {
                throw ApiException::notFound('User not found.');
            }
            if ((int) $before['is_admin'] === 1) {
                throw ApiException::unprocessable('ADMIN_PROTECTED', 'Administrator accounts cannot be anonymized.');
            }
            if (Money::toPaise($before['wallet_balance']) > 0) {
                throw ApiException::unprocessable('WALLET_NOT_EMPTY', 'Settle the wallet balance before anonymizing this account.');
            }
            $placeholder = '+0' . str_pad((string) $userId, 14, '0', STR_PAD_LEFT);
            Database::exec(
                "UPDATE users SET name = NULL, email = NULL, phone = ?, password = NULL, status = 'inactive', last_login_ip = NULL WHERE id = ?",
                [substr($placeholder, 0, 16), $userId]
            );
            Database::exec('DELETE FROM addresses WHERE user_id = ?', [$userId]);
            Database::exec('DELETE FROM cart WHERE user_id = ?', [$userId]);
            TokenService::revokeAllForUser($userId);
            return [$before, Database::one('SELECT * FROM users WHERE id = ?', [$userId])];
        });
    }
}
