<?php

declare(strict_types=1);

namespace ManasFresh\Tests\Integration;

use ManasFresh\Core\Config;
use ManasFresh\Core\Database;
use ManasFresh\Install\Installer;
use ManasFresh\Install\MigrationException;
use ManasFresh\Install\Migrator;
use ManasFresh\Tests\Support\TestDb;
use PHPUnit\Framework\TestCase;

final class SchemaAndInstallerTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!TestDb::available()) {
            self::markTestSkipped('No MySQL/MariaDB test server.');
        }
    }

    public function testFreshInstallCreatesEverythingAndIsRepeatable(): void
    {
        $env = TestDb::install('mf_test_schema_fresh');
        $pdo = $env['pdo'];
        $m = new Migrator($pdo, MF_ROOT . '/database');
        $state = $m->inspect();
        self::assertSame('installed', $state['state']);
        self::assertSame([], $state['missing_tables']);
        self::assertCount(21, array_intersect(Migrator::REQUIRED_TABLES, $m->existingTables()));
        foreach (Migrator::REQUIRED_TRIGGERS as $t) {
            self::assertTrue($m->triggerExists($t));
        }
        self::assertSame('applied', $state['migrations']['0001_base_schema']['status']);
        self::assertSame('applied', $state['migrations']['0002_base_seed']['status']);
        self::assertSame('applied', $state['migrations']['0003_otp_provider_and_retention_settings']['status']);
        self::assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM shipping_zones')->fetchColumn());
        self::assertSame(12, (int) $pdo->query('SELECT COUNT(*) FROM shipping_rates')->fetchColumn());
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM shipping_zones WHERE is_fallback = 1")->fetchColumn());
        self::assertGreaterThanOrEqual(43, strlen((string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key='app_secret_key'")->fetchColumn()));
        $count = (int) $pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn();
        // Re-running the installer is a no-op (non-destructive) and never re-seeds.
        $pdo->exec("UPDATE settings SET setting_value = 'Changed Name' WHERE setting_key = 'site_name'");
        $log = $m->install();
        self::assertContains('Schema already applied.', $log);
        self::assertContains('Seed already applied.', $log);
        self::assertSame($count, (int) $pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn());
        self::assertSame('Changed Name', $pdo->query("SELECT setting_value FROM settings WHERE setting_key='site_name'")->fetchColumn());
        // Utf8mb4 + UTC session
        self::assertSame('+00:00', $pdo->query('SELECT @@session.time_zone')->fetchColumn());
        self::assertStringStartsWith('utf8mb4', (string) $pdo->query("SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders'")->fetchColumn());
    }

    public function testWalletLedgerIsAppendOnly(): void
    {
        $env = TestDb::install('mf_test_schema_ledger');
        $pdo = $env['pdo'];
        $uid = TestDb::customer($pdo, '+919811111111', '100.00');
        foreach (['UPDATE wallet_transactions SET amount = 1 WHERE user_id = ' . $uid, 'DELETE FROM wallet_transactions WHERE user_id = ' . $uid] as $sql) {
            try {
                $pdo->exec($sql);
                self::fail('Ledger mutation allowed: ' . $sql);
            } catch (\PDOException $e) {
                self::assertStringContainsString('append-only', $e->getMessage());
            }
        }
    }

    public function testInterruptedInstallResumes(): void
    {
        $db = TestDb::createEmpty('mf_test_schema_resume');
        TestDb::privateDir('mf_test_schema_resume');
        $pdo = Database::connect($db);
        $m = new Migrator($pdo, MF_ROOT . '/database');
        $m->failAfterStatements = 7;
        try {
            $m->install();
            self::fail('Expected interruption');
        } catch (MigrationException $e) {
            self::assertStringContainsString('Re-run', $e->getMessage());
        }
        $state = $m->inspect();
        self::assertSame('partial', $state['state']);
        self::assertSame('failed', $state['migrations']['0001_base_schema']['status']);
        self::assertNotEmpty($state['missing_tables']);
        $m2 = new Migrator($pdo, MF_ROOT . '/database');
        $log = $m2->install();
        self::assertNotEmpty(array_filter($log, static fn ($l) => str_contains($l, 'already exists — skipped')));
        self::assertSame('installed', $m2->inspect()['state']);
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM settings WHERE setting_key='site_name'")->fetchColumn());
    }

    public function testForeignDatabaseIsRefused(): void
    {
        $db = TestDb::createEmpty('mf_test_schema_foreign');
        $pdo = Database::connect($db);
        $pdo->exec('CREATE TABLE users (id INT PRIMARY KEY) ENGINE=InnoDB');
        $this->expectException(MigrationException::class);
        (new Migrator($pdo, MF_ROOT . '/database'))->install();
    }

    public function testUpgradePreservesDataAndOnlyRunsPendingMigrations(): void
    {
        $env = TestDb::install('mf_test_schema_upgrade');
        $pdo = $env['pdo'];
        $uid = TestDb::customer($pdo, '+919822222222', '250.00');
        $pdo->exec("UPDATE settings SET setting_value = 'Operator Value' WHERE setting_key = 'site_tagline'");
        $pdo->exec("UPDATE settings SET setting_value = '45' WHERE setting_key = 'retention_otp_days'");
        // Simulate a new release shipping migration 0004 in a copy of the database directory.
        $dir = MF_ROOT . '/tests/.artifacts/dbdir-upgrade';
        TestDb::rrmdir($dir);
        mkdir($dir . '/migrations', 0700, true);
        foreach (['schema.sql', 'seed.sql', 'reset.sql'] as $f) {
            copy(MF_ROOT . "/database/$f", "$dir/$f");
        }
        foreach (glob(MF_ROOT . '/database/migrations/*.sql') as $f) {
            copy($f, $dir . '/migrations/' . basename($f));
        }
        file_put_contents($dir . '/migrations/0004_test_new_setting.sql', "INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`, `setting_type`, `autoload`) VALUES\n('site_tagline', 'SHOULD NOT OVERWRITE', 'text', 1),\n('new_feature_flag', '0', 'boolean', 1);\nCREATE TABLE `test_upgrade_extra` (`id` INT PRIMARY KEY) ENGINE=InnoDB;");
        $m = new Migrator($pdo, $dir);
        self::assertSame(['0004_test_new_setting'], array_keys($m->pendingMigrations()));
        $log = $m->upgrade();
        self::assertContains('Applied migration 0004_test_new_setting.', $log);
        self::assertSame('Operator Value', $pdo->query("SELECT setting_value FROM settings WHERE setting_key='site_tagline'")->fetchColumn());
        self::assertSame('45', $pdo->query("SELECT setting_value FROM settings WHERE setting_key='retention_otp_days'")->fetchColumn());
        self::assertSame('0', $pdo->query("SELECT setting_value FROM settings WHERE setting_key='new_feature_flag'")->fetchColumn());
        self::assertSame('250.00', $pdo->query("SELECT wallet_balance FROM users WHERE id = $uid")->fetchColumn());
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM wallet_transactions WHERE user_id = $uid")->fetchColumn());
        self::assertSame('4', $pdo->query("SELECT setting_value FROM settings WHERE setting_key='schema_version'")->fetchColumn());
        self::assertSame([], $m->pendingMigrations());
        // Second upgrade is a no-op.
        self::assertNotContains('Applied migration 0004_test_new_setting.', (new Migrator($pdo, $dir))->upgrade());
        // Destructive migrations are refused.
        file_put_contents($dir . '/migrations/0005_bad.sql', 'DROP TABLE `cart`;');
        try {
            (new Migrator($pdo, $dir))->upgrade();
            self::fail('Destructive migration ran');
        } catch (MigrationException $e) {
            self::assertStringContainsString('destructive', $e->getMessage());
        }
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cart'")->fetchColumn());
    }

    public function testVerificationLockAndConcurrentFinalize(): void
    {
        $env = TestDb::install('mf_test_schema_lock');
        $pdo = $env['pdo'];
        $checks = Installer::verify($pdo, false);
        $failed = array_filter($checks, static fn ($c) => !$c['ok']);
        self::assertSame([], array_values($failed), json_encode(array_values($failed)));
        // Empty secret blocks completion.
        $secret = $pdo->query("SELECT setting_value FROM settings WHERE setting_key='app_secret_key'")->fetchColumn();
        $pdo->exec("UPDATE settings SET setting_value = '' WHERE setting_key='app_secret_key'");
        try {
            Installer::finalize($pdo, hash('sha256', 'x'), false);
            self::fail('Finalized without app secret');
        } catch (MigrationException $e) {
            self::assertStringContainsString('App secret', $e->getMessage());
        }
        self::assertFileDoesNotExist(Config::installLockFile());
        $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key='app_secret_key'")->execute([$secret]);
        // Race: 6 processes finalize at the same instant → exactly one completes.
        $start = microtime(true) + 1.0;
        $results = TestDb::parallel(MF_ROOT . '/tests/tools/finalize-worker.php', array_fill(0, 6, [$start]), ['MANASFRESH_PRIVATE_DIR' => $env['private']]);
        $outs = array_column($results, 'out');
        self::assertSame(1, count(array_keys($outs, 'completed', true)), json_encode($results));
        self::assertSame(5, count(array_keys($outs, 'lost', true)));
        $lock = json_decode((string) file_get_contents(Config::installLockFile()), true);
        self::assertSame(hash('sha256', 'race-token'), $lock['setup_token_sha256']);
        self::assertSame(0o600, fileperms(Config::installLockFile()) & 0o777);
        self::assertTrue(Config::isInstalled());
        // One-time token: a token that completed the install is rejected afterwards.
        putenv('MANASFRESH_SETUP_TOKEN=race-token');
        self::assertFalse(Installer::verifySetupToken('race-token'));
        putenv('MANASFRESH_SETUP_TOKEN=another-token-0123456789abcdef');
        self::assertTrue(Installer::verifySetupToken('another-token-0123456789abcdef'));
        self::assertFalse(Installer::verifySetupToken('another-token-0123456789abcdeX'));
        putenv('MANASFRESH_SETUP_TOKEN');
        // Installer is inaccessible after install unless the admin flag is set.
        self::assertFalse(Installer::isAccessible());
        Installer::enable($env['admin_id'], 'upgrade', 1);
        self::assertTrue(Installer::isAccessible());
        Installer::disable();
        self::assertFalse(Installer::isAccessible());
    }

    public function testProductionRejectsDummyOtp(): void
    {
        $env = TestDb::install('mf_test_schema_prod');
        $pdo = $env['pdo'];
        $errors = Installer::saveStoreSettings($pdo, [
            'base_url' => 'https://shop.example.com', 'app_env' => 'production', 'timezone' => 'Asia/Kolkata', 'site_name' => 'X',
            'seller_legal_name' => 'X Pvt Ltd', 'seller_state' => 'Maharashtra', 'otp_mode' => 'dummy', 'dummy_otp' => '123456', 'wallet_enabled' => '1',
        ]);
        self::assertArrayHasKey('otp_mode', $errors);
        // Even if forced into the DB, verification fails.
        $pdo->exec("UPDATE settings SET setting_value = 'production' WHERE setting_key = 'app_env'");
        Installer::updateConfig(['app_env' => 'production', 'base_url' => 'https://shop.example.com']);
        $otp = array_values(array_filter(Installer::verify($pdo, false), static fn ($c) => $c['name'] === 'OTP configuration'))[0];
        self::assertFalse($otp['ok']);
        // Payment methods require valid configuration.
        $errors = Installer::saveStoreSettings($pdo, [
            'base_url' => 'https://shop.example.com', 'app_env' => 'production', 'timezone' => 'Asia/Kolkata', 'site_name' => 'X',
            'seller_legal_name' => 'X Pvt Ltd', 'seller_state' => 'Maharashtra', 'otp_mode' => 'sms_webhook', 'sms_webhook_url' => 'https://sms.example/send',
            'sms_webhook_token' => 'token-12345', 'upi_enabled' => '1', 'upi_id' => 'not a upi', 'bank_enabled' => '1', 'bank_account_number' => '12', 'cod_enabled' => '1',
        ]);
        self::assertArrayHasKey('upi_id', $errors);
        self::assertArrayHasKey('bank_account_number', $errors);
        $pdo->exec('DELETE FROM pincodes');
        $errors = Installer::saveStoreSettings($pdo, [
            'base_url' => 'https://shop.example.com', 'app_env' => 'production', 'timezone' => 'Asia/Kolkata', 'site_name' => 'X',
            'seller_legal_name' => 'X Pvt Ltd', 'seller_state' => 'Maharashtra', 'otp_mode' => 'sms_webhook', 'sms_webhook_url' => 'https://sms.example/send',
            'sms_webhook_token' => 'token-12345', 'cod_enabled' => '1',
        ]);
        self::assertArrayHasKey('cod_enabled', $errors);
    }

    public function testResetDropsAllTablesAndRestoresForeignKeyChecks(): void
    {
        $env = TestDb::install('mf_test_schema_reset');
        $pdo = $env['pdo'];
        $dropped = (new Migrator($pdo, MF_ROOT . '/database'))->reset();
        self::assertCount(21, $dropped);
        self::assertSame(1, (int) $pdo->query('SELECT @@session.foreign_key_checks')->fetchColumn());
        self::assertSame([], (new Migrator($pdo, MF_ROOT . '/database'))->existingTables());
    }
}
