<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Time;
use ManasFresh\Core\Validator;

final class AddressService
{
    public const MAX_ADDRESSES = 20;
    private const FIELDS = ['name', 'phone', 'address_line1', 'address_line2', 'landmark', 'city', 'state', 'pincode', 'country', 'address_type', 'is_default'];

    public static function list(int $userId): array
    {
        $rows = Database::all('SELECT * FROM addresses WHERE user_id = ? ORDER BY is_default DESC, id DESC', [$userId]);
        return array_map([self::class, 'present'], $rows);
    }

    public static function owned(int $userId, int $id): array
    {
        $row = Database::one('SELECT * FROM addresses WHERE id = ? AND user_id = ?', [$id, $userId]);
        if ($row === null) {
            throw ApiException::notFound('Address not found.', 'ADDRESS_NOT_FOUND');
        }
        return $row;
    }

    public static function present(array $a): array
    {
        return [
            'id' => (int) $a['id'],
            'name' => $a['name'],
            'phone' => $a['phone'],
            'address_line1' => $a['address_line1'],
            'address_line2' => $a['address_line2'],
            'landmark' => $a['landmark'],
            'city' => $a['city'],
            'state' => $a['state'],
            'pincode' => $a['pincode'],
            'country' => $a['country'],
            'address_type' => $a['address_type'],
            'is_default' => (int) $a['is_default'] === 1,
            'created_at' => Time::iso($a['created_at']),
            'updated_at' => Time::iso($a['updated_at']),
        ];
    }

    private static function validate(array $input, bool $partial): array
    {
        $v = Validator::make($input)->only(array_merge(self::FIELDS, ['id']));
        $req = !$partial;
        $text = '/^[\p{L}\p{M}\p{N} ,.\'\/#()&-]+$/u';
        if ($req || $v->has('name')) {
            $v->string('name', true, 150, 2, '/^[\p{L}\p{M} .\'-]+$/u', 'Name');
        }
        if ($req || $v->has('phone')) {
            $v->phone('phone');
        }
        if ($req || $v->has('address_line1')) {
            $v->string('address_line1', true, 255, 3, $text, 'Address line 1');
        }
        if ($v->has('address_line2')) {
            $v->string('address_line2', false, 255, 0, $text, 'Address line 2');
        }
        if ($v->has('landmark')) {
            $v->string('landmark', false, 150, 0, $text, 'Landmark');
        }
        if ($req || $v->has('city')) {
            $v->string('city', true, 120, 2, '/^[\p{L}\p{M} .\'-]+$/u', 'City');
        }
        if ($req || $v->has('state')) {
            $v->string('state', true, 120, 2, '/^[\p{L}\p{M} .&\'-]+$/u', 'State');
        }
        if ($req || $v->has('pincode')) {
            $v->pincode('pincode');
        }
        if ($v->has('country')) {
            $v->enum('country', ['India'], false, 'India', 'Country');
        }
        if ($req || $v->has('address_type')) {
            $v->enum('address_type', ['home', 'office', 'other'], false, 'home', 'Address type');
        }
        if ($v->has('is_default')) {
            $v->bool('is_default');
        }
        $d = $v->validated();
        unset($d['id']);
        return $d;
    }

    public static function create(int $userId, array $input): array
    {
        $d = self::validate($input, false);
        $d['country'] ??= 'India';
        return Database::transaction(static function () use ($userId, $d): array {
            // Serialize address changes per user so at most one default exists.
            Database::one('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
            $count = (int) Database::value('SELECT COUNT(*) FROM addresses WHERE user_id = ?', [$userId]);
            if ($count >= self::MAX_ADDRESSES) {
                throw ApiException::unprocessable('ADDRESS_LIMIT', 'You can save up to ' . self::MAX_ADDRESSES . ' addresses.');
            }
            $makeDefault = !empty($d['is_default']) || $count === 0;
            if ($makeDefault) {
                Database::exec('UPDATE addresses SET is_default = 0 WHERE user_id = ?', [$userId]);
            }
            $id = Database::insert(
                'INSERT INTO addresses (user_id, name, phone, address_line1, address_line2, landmark, city, state, pincode, country, address_type, is_default) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$userId, $d['name'], $d['phone'], $d['address_line1'], $d['address_line2'] ?? null, $d['landmark'] ?? null, $d['city'], $d['state'], $d['pincode'], $d['country'], $d['address_type'] ?? 'home', $makeDefault ? 1 : 0]
            );
            return self::present(self::owned($userId, $id));
        });
    }

    public static function update(int $userId, int $id, array $input): array
    {
        $d = self::validate($input, true);
        return Database::transaction(static function () use ($userId, $id, $d): array {
            Database::one('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
            self::owned($userId, $id);
            $makeDefault = $d['is_default'] ?? null;
            unset($d['is_default']);
            if ($d !== []) {
                $sets = implode(', ', array_map(static fn ($k) => "`$k` = ?", array_keys($d)));
                Database::exec("UPDATE addresses SET $sets WHERE id = ? AND user_id = ?", [...array_values($d), $id, $userId]);
            }
            if ($makeDefault === true) {
                Database::exec('UPDATE addresses SET is_default = 0 WHERE user_id = ?', [$userId]);
                Database::exec('UPDATE addresses SET is_default = 1 WHERE id = ? AND user_id = ?', [$id, $userId]);
            }
            return self::present(self::owned($userId, $id));
        });
    }

    public static function setDefault(int $userId, int $id): array
    {
        return self::update($userId, $id, ['is_default' => true]);
    }

    public static function delete(int $userId, int $id): void
    {
        Database::transaction(static function () use ($userId, $id): void {
            Database::one('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
            $row = self::owned($userId, $id);
            Database::exec('DELETE FROM addresses WHERE id = ? AND user_id = ?', [$id, $userId]);
            if ((int) $row['is_default'] === 1) {
                $next = Database::value('SELECT id FROM addresses WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$userId]);
                if ($next !== null) {
                    Database::exec('UPDATE addresses SET is_default = 1 WHERE id = ?', [(int) $next]);
                }
            }
        });
    }
}
