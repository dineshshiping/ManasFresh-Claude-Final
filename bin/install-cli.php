<?php

declare(strict_types=1);

/**
 * Non-interactive installer (CI, Docker, servers with shell access). Runs the same steps as the web installer.
 *
 *   MF_DB_HOST=127.0.0.1 MF_DB_PORT=3306 MF_DB_NAME=manasfresh MF_DB_USER=... MF_DB_PASS=... \
 *   MF_ADMIN_PASSWORD='...' MANASFRESH_SETUP_TOKEN='...' \
 *   php bin/install-cli.php --base-url=https://shop.example.com --env=production \
 *       --admin-name="Owner" --admin-email=owner@example.com --admin-phone=+919876543210 \
 *       --seller-name="ManasFresh Pvt Ltd" --seller-state=Maharashtra --timezone=Asia/Kolkata \
 *       --otp-mode=sms_webhook --sms-url=https://sms.example/send [--sms-token from MF_SMS_TOKEN] \
 *       [--upi-id=shop@upi] [--cod --starter-pincodes="411001,1,1,Pune,Maharashtra"] [--skip-http-probes]
 *
 * Secrets (DB password, admin password, SMS token, dummy OTP) are read from the environment, never argv.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Config;
use ManasFresh\Core\Database;
use ManasFresh\Install\Installer;
use ManasFresh\Install\MigrationException;
use ManasFresh\Install\Migrator;

$opts = getopt('', [
    'base-url:', 'env:', 'admin-name:', 'admin-email:', 'admin-phone:', 'seller-name:', 'seller-state:', 'seller-gstin:',
    'timezone:', 'otp-mode:', 'sms-url:', 'firebase-project:', 'upi-id:', 'bank-name:', 'bank-account-name:', 'bank-account:',
    'bank-ifsc:', 'cod', 'no-wallet', 'starter-pincodes:', 'site-name:', 'skip-http-probes', 'trusted-proxies:',
]);
$need = static function (string $k) use ($opts): string {
    if (!isset($opts[$k]) || $opts[$k] === '') {
        fwrite(STDERR, "Missing --$k\n");
        exit(2);
    }
    return (string) $opts[$k];
};
$token = (string) getenv('MANASFRESH_SETUP_TOKEN');
if (!Installer::verifySetupToken($token)) {
    fwrite(STDERR, "Setup token missing, too short (<24) or already used. Set MANASFRESH_SETUP_TOKEN.\n");
    exit(2);
}
if (Config::isInstalled()) {
    fwrite(STDERR, "Already installed (install.lock exists). Use bin/migrate.php for upgrades.\n");
    exit(3);
}
try {
    $db = ['host' => getenv('MF_DB_HOST') ?: '127.0.0.1', 'port' => (int) (getenv('MF_DB_PORT') ?: 3306), 'name' => (string) getenv('MF_DB_NAME'),
        'user' => (string) getenv('MF_DB_USER'), 'pass' => (string) getenv('MF_DB_PASS')];
    $env = $opts['env'] ?? 'production';
    $baseUrl = Config::validateBaseUrl($need('base-url'), $env !== 'development');
    echo "[1/6] Requirements\n";
    foreach (Installer::requirements() as $c) {
        if (!$c['ok'] && $c['level'] === 'error' && !str_starts_with($c['name'], 'Writable')) {
            echo "  ! {$c['name']}: {$c['detail']}\n";
        }
    }
    echo "[2/6] Database connection\n";
    $pdo = Installer::testConnection($db);
    $proxies = isset($opts['trusted-proxies']) ? array_filter(array_map('trim', explode(',', (string) $opts['trusted-proxies']))) : [];
    Installer::writeConfig($db, $baseUrl, $env, $proxies);
    Database::setPdo($pdo);
    echo "[3/6] Schema\n";
    $m = new Migrator($pdo, MF_ROOT . '/database');
    foreach ($m->install() as $line) {
        echo "  $line\n";
    }
    echo "[4/6] Admin\n";
    if (!Installer::adminExists($pdo)) {
        $pw = (string) getenv('MF_ADMIN_PASSWORD');
        $errors = Installer::createAdmin($pdo, ['name' => $need('admin-name'), 'email' => $need('admin-email'), 'phone' => $need('admin-phone'), 'password' => $pw, 'password_confirm' => $pw]);
        if ($errors !== []) {
            fwrite(STDERR, '  ' . implode("\n  ", array_map(static fn ($k, $v) => "$k: $v", array_keys($errors), $errors)) . "\n");
            exit(4);
        }
    } else {
        echo "  Admin already exists.\n";
    }
    echo "[5/6] Store settings\n";
    $in = [
        'base_url' => $baseUrl, 'app_env' => $env, 'timezone' => $opts['timezone'] ?? 'Asia/Kolkata',
        'site_name' => $opts['site-name'] ?? 'ManasFresh', 'seller_legal_name' => $need('seller-name'), 'seller_state' => $need('seller-state'),
        'seller_gstin' => $opts['seller-gstin'] ?? '', 'otp_mode' => $need('otp-mode'), 'dummy_otp' => (string) getenv('MF_DUMMY_OTP'),
        'sms_webhook_url' => $opts['sms-url'] ?? '', 'sms_webhook_token' => (string) getenv('MF_SMS_TOKEN'),
        'firebase_project_id' => $opts['firebase-project'] ?? '',
        'wallet_enabled' => !isset($opts['no-wallet']), 'upi_enabled' => isset($opts['upi-id']), 'upi_id' => $opts['upi-id'] ?? '',
        'bank_enabled' => isset($opts['bank-account']), 'bank_name' => $opts['bank-name'] ?? '', 'bank_account_name' => $opts['bank-account-name'] ?? '',
        'bank_account_number' => $opts['bank-account'] ?? '', 'bank_ifsc' => $opts['bank-ifsc'] ?? '',
        'cod_enabled' => isset($opts['cod']), 'starter_pincodes' => str_replace(';', "\n", (string) ($opts['starter-pincodes'] ?? '')),
    ];
    $errors = Installer::saveStoreSettings($pdo, $in);
    if ($errors !== []) {
        fwrite(STDERR, '  ' . implode("\n  ", array_map(static fn ($k, $v) => "$k: $v", array_keys($errors), $errors)) . "\n");
        exit(5);
    }
    echo "[6/6] Verification\n";
    $probes = !isset($opts['skip-http-probes']);
    $failed = false;
    foreach (Installer::verify($pdo, $probes) as $c) {
        echo '  ' . ($c['ok'] ? 'OK  ' : 'FAIL') . " {$c['name']}: {$c['detail']}\n";
        $failed = $failed || !$c['ok'];
    }
    if ($failed) {
        exit(6);
    }
    if (!Installer::finalize($pdo, hash('sha256', $token), $probes)) {
        fwrite(STDERR, "Another process completed the installation first.\n");
        exit(3);
    }
    echo "Installation complete. Lock written to " . Config::installLockFile() . "\n";
} catch (MigrationException $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
