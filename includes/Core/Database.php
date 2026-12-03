<?php

declare(strict_types=1);

namespace ManasFresh\Core;

use PDO;
use PDOException;
use PDOStatement;

/**
 * Central PDO connection helper. Every connection is utf8mb4, UTC, strict SQL mode,
 * native prepared statements and exception error mode.
 */
final class Database
{
    private static ?PDO $pdo = null;

    public const MYSQL_DUPLICATE = 1062;
    public const MYSQL_DEADLOCK = 1213;
    public const MYSQL_LOCK_WAIT = 1205;

    public static function connect(array $cfg, bool $withDatabase = true): PDO
    {
        $host = (string) ($cfg['host'] ?? '127.0.0.1');
        $port = (int) ($cfg['port'] ?? 3306);
        $dsn = 'mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4';
        if ($withDatabase && !empty($cfg['name'])) {
            $dsn .= ';dbname=' . $cfg['name'];
        }
        $pdo = new PDO($dsn, (string) ($cfg['user'] ?? ''), (string) ($cfg['pass'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_TIMEOUT => 10,
        ]);
        self::initializeSession($pdo);
        return $pdo;
    }

    /** Runs on every connection: UTC session timezone, utf8mb4 and strict SQL mode. */
    public static function initializeSession(PDO $pdo): void
    {
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
    }

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            if (!Config::hasDatabase()) {
                throw new \RuntimeException('Database is not configured.');
            }
            self::$pdo = self::connect(Config::get('db'));
        }
        return self::$pdo;
    }

    public static function setPdo(?PDO $pdo): void
    {
        self::$pdo = $pdo;
    }

    public static function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        foreach (array_values(array_keys($params)) as $i => $k) {
            $v = $params[$k];
            $name = is_int($k) ? $i + 1 : (str_starts_with((string) $k, ':') ? $k : ':' . $k);
            $type = match (true) {
                is_int($v) => PDO::PARAM_INT,
                is_bool($v) => PDO::PARAM_INT,
                $v === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($name, is_bool($v) ? (int) $v : $v, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    public static function value(string $sql, array $params = []): mixed
    {
        $v = self::run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function exec(string $sql, array $params = []): int
    {
        return self::run($sql, $params)->rowCount();
    }

    public static function insert(string $sql, array $params = []): int
    {
        self::run($sql, $params);
        return (int) self::pdo()->lastInsertId();
    }

    /**
     * Runs $fn inside a transaction, retrying a bounded number of times on deadlock / lock wait timeout.
     * Nested calls join the outer transaction.
     */
    public static function transaction(callable $fn, int $maxAttempts = 3): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $fn($pdo);
        }
        $attempt = 0;
        while (true) {
            $attempt++;
            $pdo->beginTransaction();
            try {
                $result = $fn($pdo);
                $pdo->commit();
                return $result;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e instanceof PDOException && self::isRetryable($e) && $attempt < $maxAttempts) {
                    usleep(random_int(20000, 80000) * $attempt);
                    continue;
                }
                throw $e;
            }
        }
    }

    public static function errorCode(PDOException $e): int
    {
        return (int) ($e->errorInfo[1] ?? 0);
    }

    public static function isDuplicate(\Throwable $e): bool
    {
        return $e instanceof PDOException && self::errorCode($e) === self::MYSQL_DUPLICATE;
    }

    public static function isRetryable(PDOException $e): bool
    {
        return in_array(self::errorCode($e), [self::MYSQL_DEADLOCK, self::MYSQL_LOCK_WAIT], true);
    }

    /** Builds "?, ?, ?" for an IN() list. */
    public static function placeholders(int $count): string
    {
        return implode(', ', array_fill(0, max(1, $count), '?'));
    }

    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
