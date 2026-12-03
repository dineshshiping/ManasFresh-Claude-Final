<?php

declare(strict_types=1);

namespace ManasFresh\Install;

use PDO;

/**
 * Applies the baseline schema (0001), the baseline seed (0002) and versioned migrations (0003+).
 *
 * MySQL DDL commits implicitly, so schema creation is NOT atomic. Instead every statement is followed by
 * an information_schema check, progress is recorded in schema_migrations, and a re-run resumes by skipping
 * objects that already exist. Seed data (DML) runs in a single transaction.
 */
final class Migrator
{
    public const REQUIRED_TABLES = [
        'users', 'settings', 'categories', 'products', 'shipping_zones', 'shipping_rates', 'pincodes', 'addresses',
        'cart', 'orders', 'order_items', 'order_status_logs', 'wallet_requests', 'wallet_transactions', 'blog_posts',
        'hero_slides', 'otp_attempts', 'schema_migrations', 'access_tokens', 'idempotency_keys', 'admin_audit_logs',
    ];
    public const REQUIRED_TRIGGERS = ['trg_wallet_transactions_no_update', 'trg_wallet_transactions_no_delete'];
    public const SCHEMA_ID = '0001_base_schema';
    public const SEED_ID = '0002_base_seed';

    /** Test hook: throw after executing this many schema statements (simulates an interrupted install). */
    public ?int $failAfterStatements = null;

    /** @var string[] */
    public array $log = [];

    public function __construct(private PDO $pdo, private string $databaseDir)
    {
    }

    public function databaseName(): string
    {
        return (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
    }

    public function existingTables(): array
    {
        $st = $this->pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }

    public function tableExists(string $name): bool
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $st->execute([$name]);
        return (int) $st->fetchColumn() === 1;
    }

    public function triggerExists(string $name): bool
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = ?');
        $st->execute([$name]);
        return (int) $st->fetchColumn() === 1;
    }

    /**
     * Describes the current database state.
     * @return array{state:string,missing_tables:string[],foreign_tables:string[],migrations:array}
     *   state: empty | partial | foreign | installed
     */
    public function inspect(): array
    {
        $existing = $this->existingTables();
        $required = self::REQUIRED_TABLES;
        $present = array_values(array_intersect($required, $existing));
        $missing = array_values(array_diff($required, $existing));
        $foreign = array_values(array_diff($existing, $required));
        $migrations = $this->tableExists('schema_migrations') ? $this->migrationRows() : [];
        if ($present === []) {
            $state = 'empty';
        } elseif (!in_array('schema_migrations', $present, true)) {
            $state = 'foreign'; // tables we did not create (no migration bookkeeping)
        } elseif ($missing === [] && ($migrations[self::SCHEMA_ID]['status'] ?? null) === 'applied' && ($migrations[self::SEED_ID]['status'] ?? null) === 'applied') {
            $state = 'installed';
        } else {
            $state = 'partial';
        }
        return ['state' => $state, 'missing_tables' => $missing, 'foreign_tables' => $foreign, 'migrations' => $migrations];
    }

    public function migrationRows(): array
    {
        $rows = [];
        foreach ($this->pdo->query('SELECT * FROM schema_migrations ORDER BY migration_id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[$r['migration_id']] = $r;
        }
        return $rows;
    }

    /** Fresh install or resume of an interrupted install: schema → seed → versioned migrations. */
    public function install(): array
    {
        $this->withLock(function (): void {
            $state = $this->inspect();
            if ($state['state'] === 'foreign') {
                throw new MigrationException('The database already contains application tables that were not created by this installer (no schema_migrations table). Use an empty dedicated database, or restore your backup.');
            }
            $this->applySchema();
            $this->applySeed();
            $this->applyPending();
        });
        return $this->log;
    }

    /** Upgrade path: only unapplied versioned migrations. Never runs seed or reset. */
    public function upgrade(): array
    {
        $this->withLock(function (): void {
            $state = $this->inspect();
            if ($state['state'] !== 'installed') {
                throw new MigrationException('The base schema is not fully installed; run the installer instead of an upgrade.');
            }
            $this->applyPending();
        });
        return $this->log;
    }

    private function withLock(callable $fn): void
    {
        $got = (int) $this->pdo->query("SELECT GET_LOCK('manasfresh_migrations', 30)")->fetchColumn();
        if ($got !== 1) {
            throw new MigrationException('Another installation or migration is running. Wait for it to finish and retry.');
        }
        try {
            $fn();
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('manasfresh_migrations')");
        }
    }

    public function schemaChecksum(): string
    {
        return hash_file('sha256', $this->databaseDir . '/schema.sql');
    }

    private function applySchema(): void
    {
        $rows = $this->tableExists('schema_migrations') ? $this->migrationRows() : [];
        if (($rows[self::SCHEMA_ID]['status'] ?? null) === 'applied') {
            $this->log[] = 'Schema already applied.';
            return;
        }
        $statements = SqlSplitter::split((string) file_get_contents($this->databaseDir . '/schema.sql'));
        $checksum = $this->schemaChecksum();
        $total = count($statements);
        $executed = 0;
        foreach ($statements as $i => $sql) {
            $step = $i + 1;
            $target = SqlSplitter::target($sql);
            if ($target === null) {
                throw new MigrationException("schema.sql statement $step is not a CREATE TABLE/TRIGGER statement; refusing to run it.");
            }
            $exists = $target['type'] === 'table' ? $this->tableExists($target['name']) : $this->triggerExists($target['name']);
            if ($exists) {
                $this->log[] = "Step $step/$total: {$target['type']} {$target['name']} already exists — skipped.";
            } else {
                if ($this->failAfterStatements !== null && $executed >= $this->failAfterStatements) {
                    $this->recordFailure(self::SCHEMA_ID, $checksum, "Interrupted before step $step/$total ({$target['type']} {$target['name']}).");
                    throw new MigrationException("Installation interrupted before step $step/$total. Re-run the installer to resume; completed steps are skipped.");
                }
                try {
                    $this->pdo->exec($sql);
                } catch (\PDOException $e) {
                    $msg = "Step $step/$total failed creating {$target['type']} {$target['name']}: " . $this->safeError($e);
                    $this->recordFailure(self::SCHEMA_ID, $checksum, $msg);
                    $hint = match ((int) ($e->errorInfo[1] ?? 0)) {
                        1419 => ' The server has binary logging enabled and this database user lacks SUPER. Ask your host to set log_bin_trust_function_creators=1 (or grant the needed privilege), then re-run: completed steps will be skipped.',
                        1142, 1044 => ' The database user lacks a required privilege (CREATE, ALTER, INDEX, REFERENCES, TRIGGER). Grant it and re-run: completed steps will be skipped.',
                        default => ' Fix the cause and re-run: completed steps will be skipped. Alternatively drop the partial tables (Reset) or restore your backup.',
                    };
                    throw new MigrationException($msg . $hint);
                }
                $executed++;
                $verified = $target['type'] === 'table' ? $this->tableExists($target['name']) : $this->triggerExists($target['name']);
                if (!$verified) {
                    $msg = "Step $step/$total: {$target['type']} {$target['name']} was not found after creation.";
                    $this->recordFailure(self::SCHEMA_ID, $checksum, $msg);
                    throw new MigrationException($msg);
                }
                $this->log[] = "Step $step/$total: created {$target['type']} {$target['name']}.";
            }
            if ($target['name'] === 'schema_migrations' || $this->tableExists('schema_migrations')) {
                $this->recordRunning(self::SCHEMA_ID, $checksum, "Completed step $step/$total");
            }
        }
        foreach (self::REQUIRED_TABLES as $t) {
            if (!$this->tableExists($t)) {
                throw new MigrationException("Verification failed: table $t is missing.");
            }
        }
        foreach (self::REQUIRED_TRIGGERS as $t) {
            if (!$this->triggerExists($t)) {
                throw new MigrationException("Verification failed: trigger $t is missing.");
            }
        }
        $this->recordApplied(self::SCHEMA_ID, $checksum);
    }

    private function applySeed(): void
    {
        $rows = $this->migrationRows();
        if (($rows[self::SEED_ID]['status'] ?? null) === 'applied') {
            $this->log[] = 'Seed already applied.';
            return;
        }
        $checksum = hash_file('sha256', $this->databaseDir . '/seed.sql');
        $hasData = (int) $this->pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn() > 0;
        if ($hasData) {
            throw new MigrationException('Settings already contain data but the seed is not recorded as applied. Refusing to overwrite configured values; restore a backup or reset the database.');
        }
        $this->recordRunning(self::SEED_ID, $checksum, 'Seeding');
        $this->pdo->beginTransaction();
        try {
            foreach (SqlSplitter::split((string) file_get_contents($this->databaseDir . '/seed.sql')) as $sql) {
                if (!preg_match('/^INSERT\s+INTO/i', $sql)) {
                    throw new MigrationException('seed.sql may only contain INSERT statements.');
                }
                $this->pdo->exec($sql);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->recordFailure(self::SEED_ID, $checksum, 'Seed failed and was rolled back: ' . $this->safeError($e));
            throw new MigrationException('Seeding failed and was rolled back. Re-run the installer to retry. ' . $this->safeError($e));
        }
        $this->recordApplied(self::SEED_ID, $checksum);
        $this->log[] = 'Seed data inserted.';
    }

    /** @return array<string,string> migration id => file path for versioned migrations */
    public function availableMigrations(): array
    {
        $files = glob($this->databaseDir . '/migrations/[0-9][0-9][0-9][0-9]_*.sql') ?: [];
        sort($files, SORT_STRING);
        $out = [];
        foreach ($files as $f) {
            $out[basename($f, '.sql')] = $f;
        }
        return $out;
    }

    public function pendingMigrations(): array
    {
        $applied = $this->tableExists('schema_migrations') ? $this->migrationRows() : [];
        return array_filter($this->availableMigrations(), static fn ($id) => ($applied[$id]['status'] ?? null) !== 'applied', ARRAY_FILTER_USE_KEY);
    }

    public function applyPending(): void
    {
        $applied = $this->migrationRows();
        foreach ($this->availableMigrations() as $id => $file) {
            $checksum = hash_file('sha256', $file);
            if (($applied[$id]['status'] ?? null) === 'applied') {
                if (!hash_equals($applied[$id]['checksum'], $checksum)) {
                    $this->log[] = "WARNING: migration $id changed after being applied (checksum mismatch). It was not re-run.";
                }
                continue;
            }
            $this->recordRunning($id, $checksum, 'Running');
            $statements = SqlSplitter::split((string) file_get_contents($file));
            foreach ($statements as $i => $sql) {
                if (preg_match('/^\s*(DROP|TRUNCATE|DELETE)\b/i', $sql)) {
                    $this->recordFailure($id, $checksum, 'Destructive statement refused at statement ' . ($i + 1));
                    throw new MigrationException("Migration $id contains a destructive statement; refusing to run it.");
                }
                $target = SqlSplitter::target($sql);
                if ($target !== null && ($target['type'] === 'table' ? $this->tableExists($target['name']) : $this->triggerExists($target['name']))) {
                    continue;
                }
                try {
                    $this->pdo->exec($sql);
                } catch (\PDOException $e) {
                    $msg = "Migration $id failed at statement " . ($i + 1) . '/' . count($statements) . ': ' . $this->safeError($e);
                    $this->recordFailure($id, $checksum, $msg);
                    throw new MigrationException($msg . ' Earlier statements of this migration may already be applied (DDL is not transactional). Fix the cause and re-run the upgrade.');
                }
            }
            $this->recordApplied($id, $checksum);
            $this->log[] = "Applied migration $id.";
        }
        $latest = array_key_last($this->availableMigrations());
        $version = $latest !== null ? (int) substr($latest, 0, 4) : 2;
        $this->pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'schema_version'")->execute([(string) $version]);
    }

    private function recordRunning(string $id, string $checksum, string $note): void
    {
        $st = $this->pdo->prepare(
            "INSERT INTO schema_migrations (migration_id, checksum, status, started_at, error_message) VALUES (?, ?, 'running', UTC_TIMESTAMP(), ?)
             ON DUPLICATE KEY UPDATE checksum = VALUES(checksum), status = IF(status = 'applied', 'applied', 'running'), error_message = VALUES(error_message)"
        );
        $st->execute([$id, $checksum, mb_substr($note, 0, 500)]);
    }

    private function recordApplied(string $id, string $checksum): void
    {
        $st = $this->pdo->prepare(
            "INSERT INTO schema_migrations (migration_id, checksum, status, started_at, completed_at) VALUES (?, ?, 'applied', UTC_TIMESTAMP(), UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE checksum = VALUES(checksum), status = 'applied', completed_at = UTC_TIMESTAMP(), error_message = NULL"
        );
        $st->execute([$id, $checksum]);
    }

    private function recordFailure(string $id, string $checksum, string $message): void
    {
        if (!$this->tableExists('schema_migrations')) {
            return;
        }
        $st = $this->pdo->prepare(
            "INSERT INTO schema_migrations (migration_id, checksum, status, started_at, error_message) VALUES (?, ?, 'failed', UTC_TIMESTAMP(), ?)
             ON DUPLICATE KEY UPDATE status = 'failed', error_message = VALUES(error_message)"
        );
        $st->execute([$id, $checksum, mb_substr($message, 0, 500)]);
    }

    /** Strips credentials/paths from driver messages while keeping the actionable part. */
    private function safeError(\Throwable $e): string
    {
        $msg = $e instanceof \PDOException ? (string) ($e->errorInfo[2] ?? $e->getMessage()) : $e->getMessage();
        $msg = preg_replace("/'[^']*'@'[^']*'/", "'<user>'@'<host>'", $msg) ?? $msg;
        return mb_substr($msg, 0, 300);
    }

    /** Destructive reset (reset.sql). FOREIGN_KEY_CHECKS is always restored on the same connection. */
    public function reset(): array
    {
        $statements = SqlSplitter::split((string) file_get_contents($this->databaseDir . '/reset.sql'));
        $dropped = [];
        try {
            foreach ($statements as $sql) {
                if (preg_match('/^SET\s+FOREIGN_KEY_CHECKS/i', $sql)) {
                    $this->pdo->exec($sql);
                    continue;
                }
                if (!preg_match('/^DROP\s+TABLE\s+IF\s+EXISTS\s+`([a-z_]+)`$/i', $sql, $m) || !in_array($m[1], self::REQUIRED_TABLES, true)) {
                    throw new MigrationException('reset.sql contains an unexpected statement; refusing to continue.');
                }
                $this->pdo->exec($sql);
                $dropped[] = $m[1];
            }
        } finally {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
        return $dropped;
    }
}
