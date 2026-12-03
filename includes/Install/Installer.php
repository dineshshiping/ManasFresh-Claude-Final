<?php

declare(strict_types=1);

namespace ManasFresh\Install;

use ManasFresh\Core\Config;
use ManasFresh\Core\Database;
use ManasFresh\Core\Phone;
use ManasFresh\Services\GstCalculator;
use ManasFresh\Services\OtpService;
use PDO;

/**
 * Installer domain logic shared by the web installer, CLI tools and tests.
 */
final class Installer
{
    public const REQUIRED_EXTENSIONS = ['pdo_mysql', 'json', 'mbstring', 'openssl', 'fileinfo', 'curl', 'gd'];
    public const MIN_UPLOAD_BYTES = 6 * 1024 * 1024;

    // ---- Access control -----------------------------------------------------------------

    /** Installer is reachable when not installed, or when an admin explicitly enabled it (server-side flag). */
    public static function isAccessible(): bool
    {
        if (!Config::isInstalled()) {
            return true;
        }
        return self::enableFlag() !== null;
    }

    public static function enableFlag(): ?array
    {
        $file = Config::installerEnableFile();
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data) || (int) ($data['expires_at'] ?? 0) < time()) {
            @unlink($file);
            return null;
        }
        return $data;
    }

    public static function enable(int $adminId, string $mode, int $minutes = 30): void
    {
        if (!in_array($mode, ['upgrade', 'reset'], true)) {
            throw new \InvalidArgumentException('Invalid installer mode.');
        }
        self::atomicWrite(Config::installerEnableFile(), json_encode([
            'enabled_by' => $adminId, 'mode' => $mode, 'expires_at' => time() + $minutes * 60, 'nonce' => bin2hex(random_bytes(8)),
        ]), 0600);
    }

    public static function disable(): void
    {
        @unlink(Config::installerEnableFile());
    }

    /** Verifies the one-time setup token (constant-time) and that it was not used by a completed install. */
    public static function verifySetupToken(string $provided): bool
    {
        $expected = Config::setupToken();
        if ($expected === null || strlen($expected) < 24 || $provided === '') {
            return false;
        }
        if (!hash_equals($expected, $provided)) {
            return false;
        }
        $lock = self::lockData();
        if ($lock !== null && isset($lock['setup_token_sha256']) && hash_equals((string) $lock['setup_token_sha256'], hash('sha256', $provided))) {
            return false; // one-time: a token that completed an installation cannot be reused
        }
        return true;
    }

    public static function lockData(): ?array
    {
        $f = Config::installLockFile();
        if (!is_file($f)) {
            return null;
        }
        $d = json_decode((string) file_get_contents($f), true);
        return is_array($d) ? $d : [];
    }

    // ---- Step 1: requirements -----------------------------------------------------------

    /** @return array<int,array{name:string,ok:bool,level:string,detail:string}> */
    public static function requirements(?string $probeBaseUrl = null): array
    {
        $checks = [];
        $add = static function (string $name, bool $ok, string $detail, string $level = 'error') use (&$checks): void {
            $checks[] = ['name' => $name, 'ok' => $ok, 'level' => $ok ? 'ok' : $level, 'detail' => $detail];
        };
        $add('PHP 8.1 or newer', PHP_VERSION_ID >= 80100, 'Running PHP ' . PHP_VERSION);
        foreach (self::REQUIRED_EXTENSIONS as $ext) {
            $add("PHP extension: $ext", extension_loaded($ext), extension_loaded($ext) ? 'Loaded' : "Enable the $ext extension in your PHP settings.");
        }
        $add('GD JPEG/PNG/WebP support', function_exists('imagecreatefromjpeg') && function_exists('imagecreatefrompng') && function_exists('imagewebp'),
            'Image re-encoding uses GD with JPEG, PNG and WebP support.');
        $software = (string) ($_SERVER['SERVER_SOFTWARE'] ?? '');
        $isApache = stripos($software, 'apache') !== false || function_exists('apache_get_version');
        $version = function_exists('apache_get_version') ? (string) apache_get_version() : $software;
        $add('Apache 2.4', $isApache && (preg_match('#Apache/2\.4#', $version) === 1 || !preg_match('#Apache/\d#', $version)),
            $isApache ? ($version !== '' ? $version : 'Apache detected (version hidden)') : 'Web server is "' . ($software ?: 'CLI') . '". Apache 2.4 with AllowOverride is required for the bundled .htaccess protections.', 'warning');
        $add('mod_rewrite', !function_exists('apache_get_modules') || in_array('mod_rewrite', apache_get_modules(), true),
            'Needed for Authorization header forwarding and deny rules.', 'warning');
        $upload = self::iniBytes((string) ini_get('upload_max_filesize'));
        $post = self::iniBytes((string) ini_get('post_max_size'));
        $add('upload_max_filesize ≥ 6M', $upload >= self::MIN_UPLOAD_BYTES, 'Current: ' . ini_get('upload_max_filesize'));
        $add('post_max_size ≥ 8M', $post >= 8 * 1024 * 1024, 'Current: ' . ini_get('post_max_size'));
        $add('file_uploads enabled', (bool) ini_get('file_uploads'), 'file_uploads must be On.');
        foreach ([Config::uploadDir(), Config::logDir(), Config::cacheDir()] as $dir) {
            $ok = (is_dir($dir) || @mkdir($dir, 0755, true)) && is_writable($dir);
            $add('Writable: ' . self::relative($dir), $ok, $ok ? 'Writable' : 'Make this directory writable by the web server user.');
        }
        $priv = self::ensurePrivateDir();
        $add('Private directory', $priv['ok'], $priv['detail'], $priv['ok'] ? 'ok' : 'error');
        $add('Setup token configured', Config::setupToken() !== null && strlen((string) Config::setupToken()) >= 24,
            'Set MANASFRESH_SETUP_TOKEN (≥24 chars) or write it to ' . Config::setupTokenFile());
        if ($probeBaseUrl !== null && $probeBaseUrl !== '') {
            foreach (self::httpProbes($probeBaseUrl) as $p) {
                $checks[] = $p;
            }
        }
        return $checks;
    }

    public static function iniBytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return PHP_INT_MAX;
        }
        $unit = strtolower(substr($v, -1));
        $n = (int) $v;
        return match ($unit) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }

    private static function relative(string $path): string
    {
        return str_starts_with($path, MF_ROOT) ? ltrim(substr($path, strlen(MF_ROOT)), '/') : $path;
    }

    /** Creates the private directory (outside the document root when possible). */
    public static function ensurePrivateDir(): array
    {
        $dir = Config::privateDir();
        $outside = dirname(MF_ROOT) . '/manasfresh-private';
        $inside = MF_ROOT . '/storage/private';
        $envSet = getenv('MANASFRESH_PRIVATE_DIR') !== false && getenv('MANASFRESH_PRIVATE_DIR') !== '';
        // Prefer a directory outside the document root, unless an install already lives inside.
        if (!$envSet && $dir === $inside && !is_file("$inside/config.php") && !is_file("$inside/install.lock")
            && is_writable(dirname(MF_ROOT)) && @mkdir($outside, 0700, true)) {
            $dir = $outside;
        }
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return ['ok' => false, 'detail' => 'Could not create a private directory. Create ' . $outside . ' (preferred) or storage/private and make it writable.'];
        }
        foreach (['payment-proofs'] as $sub) {
            if (!is_dir("$dir/$sub")) {
                @mkdir("$dir/$sub", 0700, true);
            }
        }
        if (!is_writable($dir)) {
            return ['ok' => false, 'detail' => "$dir is not writable by the web server user."];
        }
        Config::reset();
        $inside = Config::privateDirInsideDocroot();
        return ['ok' => true, 'detail' => $inside
            ? 'Using storage/private inside the project (protected by .htaccess deny rules; HTTP denial is verified in step 6). Moving it outside the document root is recommended.'
            : 'Using ' . Config::privateDir() . ' (outside the document root).'];
    }

    // ---- HTTP denial probes --------------------------------------------------------------

    /**
     * Requests protected files through the web server; any 200 with content is a failure.
     * @return array<int,array{name:string,ok:bool,level:string,detail:string}>
     */
    public static function httpProbes(string $baseUrl): array
    {
        $paths = [
            'database/schema.sql', 'database/reset.sql', 'includes/bootstrap.php', 'config/config.example.php',
            'storage/logs/.htaccess-probe.log', 'storage/private/.htaccess-probe.txt', 'composer.json', '.env.example',
            'uploads/images/.probe.php', 'tests/bootstrap.php',
        ];
        self::writeProbeFiles();
        $out = [];
        $inside = Config::privateDirInsideDocroot();
        foreach ($paths as $p) {
            [$status, $body] = self::httpGet(rtrim($baseUrl, '/') . '/' . $p);
            if ($status === 0) {
                $out[] = ['name' => "HTTP deny: /$p", 'ok' => false, 'level' => $inside ? 'error' : 'warning',
                    'detail' => 'Could not reach the site from the server (loopback request failed). Check BASE_URL; verify manually that this URL returns 403/404.'];
                continue;
            }
            $leak = $status >= 200 && $status < 300 && $body !== '' && (str_contains($body, 'PROBE-') || str_contains($body, 'CREATE TABLE') || str_contains($body, '<?php') || str_contains($body, 'DROP TABLE') || str_contains($body, '"require"') || str_contains($body, 'MF_'));
            $executed = $p === 'uploads/images/.probe.php' && str_contains($body, 'EXECUTED-');
            $ok = !$leak && !$executed && ($status === 403 || $status === 404 || $status === 401);
            $out[] = ['name' => "HTTP deny: /$p", 'ok' => $ok, 'level' => 'error', 'detail' => $ok ? "Blocked (HTTP $status)" : "Returned HTTP $status — the file is downloadable or executable. Enable AllowOverride All for .htaccess or add the deny rules to your vhost."];
        }
        [$aStatus, $aBody] = self::httpGet(rtrim($baseUrl, '/') . '/install/index.php?probe=auth', ['Authorization: Bearer probe-' . str_repeat('a', 30)]);
        $authOk = $aStatus === 200 && str_contains($aBody, '"authorization":true');
        $out[] = ['name' => 'Authorization header forwarding', 'ok' => $authOk, 'level' => 'error',
            'detail' => $authOk ? 'Bearer tokens reach PHP.' : 'PHP did not receive the Authorization header. Keep the RewriteRule/SetEnvIf lines from .htaccess (or add CGIPassAuth On).'];
        self::removeProbeFiles();
        return $out;
    }

    private static function writeProbeFiles(): void
    {
        @file_put_contents(Config::logDir() . '/.htaccess-probe.log', 'PROBE-LOG');
        @file_put_contents(MF_ROOT . '/storage/private/.htaccess-probe.txt', 'PROBE-PRIVATE');
        @file_put_contents(Config::uploadDir() . '/.probe.php', '<?php echo "EXECUTED-" . "PROBE";');
    }

    private static function removeProbeFiles(): void
    {
        @unlink(Config::logDir() . '/.htaccess-probe.log');
        @unlink(MF_ROOT . '/storage/private/.htaccess-probe.txt');
        @unlink(Config::uploadDir() . '/.probe.php');
    }

    /** @return array{0:int,1:string} */
    public static function httpGet(string $url, array $headers = []): array
    {
        if (!function_exists('curl_init')) {
            return [0, ''];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => Config::isProduction(), CURLOPT_SSL_VERIFYHOST => Config::isProduction() ? 2 : 0,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$body === false ? 0 : $status, is_string($body) ? substr($body, 0, 20000) : ''];
    }

    // ---- Step 2: database config -------------------------------------------------------

    public static function testConnection(array $db): PDO
    {
        if (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', (string) ($db['name'] ?? ''))) {
            throw new MigrationException('Database name may only contain letters, digits, "_", "-" or "$".');
        }
        try {
            $pdo = Database::connect($db);
        } catch (\PDOException $e) {
            $code = (int) ($e->errorInfo[1] ?? $e->getCode());
            throw new MigrationException(match (true) {
                $code === 1045 => 'Access denied: check the database username and password.',
                $code === 1049 => 'Database "' . $db['name'] . '" does not exist. Create it (empty, utf8mb4) in your hosting panel first.',
                $code === 2002 || $code === 2006 => 'Cannot reach the database server. Check host and port (often "localhost" on shared hosting).',
                default => 'Could not connect to the database (error ' . $code . '). Check host, port, name, user and password.',
            });
        }
        $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        $isMaria = stripos($version, 'mariadb') !== false;
        preg_match('/^(\d+)\.(\d+)/', $version, $m);
        $num = ((int) ($m[1] ?? 0)) * 100 + (int) ($m[2] ?? 0);
        if (($isMaria && $num < 1003) || (!$isMaria && $num < 507)) {
            throw new MigrationException("Database server $version is too old. MySQL 5.7+ or MariaDB 10.3+ is required.");
        }
        $engine = $pdo->query("SELECT SUPPORT FROM information_schema.ENGINES WHERE ENGINE = 'InnoDB'")->fetchColumn();
        if (!in_array($engine, ['YES', 'DEFAULT'], true)) {
            throw new MigrationException('InnoDB is not available on this database server.');
        }
        return $pdo;
    }

    /**
     * Writes the private config file atomically with mode 0600. The file is non-renderable PHP:
     * it exits immediately when requested directly.
     */
    public static function writeConfig(array $db, string $baseUrl, string $env, array $trustedProxies = []): string
    {
        $priv = self::ensurePrivateDir();
        if (!$priv['ok']) {
            throw new MigrationException($priv['detail']);
        }
        $config = [
            'db' => [
                'host' => (string) $db['host'], 'port' => (int) ($db['port'] ?? 3306), 'name' => (string) $db['name'],
                'user' => (string) $db['user'], 'pass' => (string) $db['pass'],
            ],
            'base_url' => $baseUrl,
            'app_env' => $env,
            'trusted_proxies' => array_values($trustedProxies),
            'written_at' => gmdate('c'),
        ];
        // JSON payload behind a PHP guard: requesting the file through PHP prints nothing, and the app
        // reads it with file_get_contents(), so OPcache can never serve a stale copy after a rewrite.
        $php = Config::CONFIG_HEADER . "\n"
            . json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        $file = Config::configFile();
        self::atomicWrite($file, $php, 0600);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
        Config::reset();
        return $file;
    }

    public static function updateConfig(array $changes): void
    {
        $current = Config::load();
        unset($current['db']['__']);
        $merged = array_replace_recursive($current, $changes);
        self::writeConfig($merged['db'], (string) $merged['base_url'], (string) $merged['app_env'], (array) ($merged['trusted_proxies'] ?? []));
    }

    public static function atomicWrite(string $file, string $content, int $mode): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            throw new MigrationException("Cannot create directory $dir.");
        }
        $tmp = $dir . '/.' . basename($file) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $old = umask(0077);
        try {
            if (file_put_contents($tmp, $content, LOCK_EX) === false) {
                throw new MigrationException("Cannot write $file. Check directory permissions.");
            }
            @chmod($tmp, $mode);
            if (!rename($tmp, $file)) {
                @unlink($tmp);
                throw new MigrationException("Cannot move the new file into place at $file.");
            }
        } finally {
            umask($old);
        }
    }

    // ---- Step 4: admin -------------------------------------------------------------------

    public static function adminExists(PDO $pdo): bool
    {
        return (int) $pdo->query("SELECT COUNT(*) FROM users WHERE is_admin = 1 AND status = 'active' AND password IS NOT NULL")->fetchColumn() > 0;
    }

    /** @return array<string,string> field errors (empty on success) */
    public static function createAdmin(PDO $pdo, array $in): array
    {
        $errors = [];
        $name = trim((string) ($in['name'] ?? ''));
        $email = strtolower(trim((string) ($in['email'] ?? '')));
        $phone = Phone::normalize((string) ($in['phone'] ?? ''));
        $password = (string) ($in['password'] ?? '');
        if (mb_strlen($name) < 2 || mb_strlen($name) > 150) {
            $errors['name'] = 'Enter the administrator name (2-150 characters).';
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 190) {
            $errors['email'] = 'Enter a valid email address.';
        }
        if ($phone === null) {
            $errors['phone'] = 'Enter a valid mobile number (E.164, e.g. +919876543210).';
        }
        if (strlen($password) < 12 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            $errors['password'] = 'Use at least 12 characters including letters and digits.';
        } elseif ($password !== (string) ($in['password_confirm'] ?? '')) {
            $errors['password_confirm'] = 'Passwords do not match.';
        }
        if ($errors !== []) {
            return $errors;
        }
        $st = $pdo->prepare('SELECT id, email, phone FROM users WHERE email = ? OR phone = ?');
        $st->execute([$email, $phone]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['email'] === $email) {
                $errors['email'] = 'This email already belongs to an account.';
            }
            if ($r['phone'] === $phone) {
                $errors['phone'] = 'This phone already belongs to an account.';
            }
        }
        if ($errors !== []) {
            return $errors;
        }
        $ins = $pdo->prepare("INSERT INTO users (name, email, phone, password, is_admin, status) VALUES (?, ?, ?, ?, 1, 'active')");
        $ins->execute([$name, $email, $phone, password_hash($password, PASSWORD_DEFAULT)]);
        return [];
    }

    // ---- Step 5: settings ----------------------------------------------------------------

    public static function ensureAppSecret(PDO $pdo): void
    {
        $cur = (string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'app_secret_key'")->fetchColumn();
        if (strlen($cur) < 43) {
            $secret = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
            $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'app_secret_key'")->execute([$secret]);
        }
    }

    /**
     * Validates and stores step-5 settings. Payment methods are enabled only when their configuration is valid.
     * @return array<string,string> field errors
     */
    public static function saveStoreSettings(PDO $pdo, array $in): array
    {
        $errors = [];
        $env = (string) ($in['app_env'] ?? 'production');
        if (!in_array($env, Config::ENVIRONMENTS, true)) {
            $errors['app_env'] = 'Choose production, staging or development.';
        }
        try {
            $baseUrl = Config::validateBaseUrl((string) ($in['base_url'] ?? ''), $env !== 'development');
        } catch (\InvalidArgumentException $e) {
            $errors['base_url'] = $e->getMessage();
            $baseUrl = '';
        }
        $tz = (string) ($in['timezone'] ?? '');
        if (!in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            $errors['timezone'] = 'Choose a valid IANA timezone, e.g. Asia/Kolkata.';
        }
        $siteName = trim((string) ($in['site_name'] ?? ''));
        if ($siteName === '' || mb_strlen($siteName) > 100) {
            $errors['site_name'] = 'Store name is required.';
        }
        $siteEmail = trim((string) ($in['site_email'] ?? ''));
        if ($siteEmail !== '' && filter_var($siteEmail, FILTER_VALIDATE_EMAIL) === false) {
            $errors['site_email'] = 'Enter a valid email.';
        }
        $sitePhone = trim((string) ($in['site_phone'] ?? ''));
        if ($sitePhone !== '' && Phone::normalize($sitePhone) === null) {
            $errors['site_phone'] = 'Enter a valid phone.';
        }
        $legal = trim((string) ($in['seller_legal_name'] ?? ''));
        if (mb_strlen($legal) < 2 || mb_strlen($legal) > 190) {
            $errors['seller_legal_name'] = 'Seller legal name is required for invoices/receipts.';
        }
        $state = (string) ($in['seller_state'] ?? '');
        if (!in_array($state, GstCalculator::INDIAN_STATES, true)) {
            $errors['seller_state'] = 'Choose the seller state (used for CGST/SGST vs IGST).';
        }
        $gstin = strtoupper(trim((string) ($in['seller_gstin'] ?? '')));
        if ($gstin !== '' && !GstCalculator::isValidGstin($gstin)) {
            $errors['seller_gstin'] = 'GSTIN format is invalid (15 characters, e.g. 27ABCDE1234F1Z5). Leave empty if not registered.';
        }

        $otpMode = (string) ($in['otp_mode'] ?? '');
        if (!in_array($otpMode, ['dummy', 'firebase', 'sms_webhook'], true)) {
            $errors['otp_mode'] = 'Choose an OTP provider.';
        }
        $dummy = trim((string) ($in['dummy_otp'] ?? ''));
        if ($otpMode === 'dummy') {
            if ($env === 'production') {
                $errors['otp_mode'] = 'Dummy OTP is not allowed in production. Choose Firebase or SMS webhook.';
            } elseif (!preg_match('/^\d{6}$/', $dummy)) {
                $errors['dummy_otp'] = 'Dummy OTP must be 6 digits.';
            }
        }
        if ($otpMode === 'firebase') {
            if (!preg_match('/^[a-z0-9-]{4,40}$/', (string) ($in['firebase_project_id'] ?? ''))) {
                $errors['firebase_project_id'] = 'Enter the Firebase project ID.';
            }
            if (!class_exists(\Firebase\JWT\JWT::class)) {
                $errors['otp_mode'] = 'Firebase verification needs Composer dependencies (vendor/). Run "composer install --no-dev" and upload vendor/.';
            }
        }
        if ($otpMode === 'sms_webhook') {
            $u = (string) ($in['sms_webhook_url'] ?? '');
            if (!preg_match('#^https://#', $u) || filter_var($u, FILTER_VALIDATE_URL) === false) {
                $errors['sms_webhook_url'] = 'Enter the https:// SMS gateway webhook URL.';
            }
            if (strlen(trim((string) ($in['sms_webhook_token'] ?? ''))) < 8) {
                $errors['sms_webhook_token'] = 'Enter the SMS gateway API token.';
            }
        }

        $upi = !empty($in['upi_enabled']);
        $bank = !empty($in['bank_enabled']);
        $cod = !empty($in['cod_enabled']);
        $wallet = !empty($in['wallet_enabled']);
        if ($upi && !preg_match('/^[A-Za-z0-9._-]{2,256}@[A-Za-z]{2,64}$/', (string) ($in['upi_id'] ?? ''))) {
            $errors['upi_id'] = 'Enter a valid UPI ID (name@bank) or disable UPI.';
        }
        if ($bank) {
            if (!preg_match('/^\d{9,18}$/', (string) ($in['bank_account_number'] ?? ''))) {
                $errors['bank_account_number'] = 'Enter a valid account number or disable bank transfer.';
            }
            if (!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', strtoupper((string) ($in['bank_ifsc'] ?? '')))) {
                $errors['bank_ifsc'] = 'Enter a valid IFSC (e.g. HDFC0001234).';
            }
            if (trim((string) ($in['bank_account_name'] ?? '')) === '' || trim((string) ($in['bank_name'] ?? '')) === '') {
                $errors['bank_account_name'] = 'Bank name and account holder name are required.';
            }
        }
        $pincodes = self::parseStarterPincodes((string) ($in['starter_pincodes'] ?? ''), $errors);
        $existingCod = (int) $pdo->query("SELECT COUNT(*) FROM pincodes p JOIN shipping_zones z ON z.id = p.zone_id WHERE p.status = 'active' AND p.is_cod_available = 1 AND z.status = 'active'")->fetchColumn();
        $newCod = count(array_filter($pincodes, static fn ($p) => $p['cod']));
        if ($cod && $existingCod + $newCod === 0) {
            $errors['cod_enabled'] = 'COD needs at least one active pincode mapping with COD allowed (add starter pincodes below).';
        }
        if (!$upi && !$bank && !$cod && !$wallet) {
            $errors['payment'] = 'Enable at least one payment method.';
        }
        $rates = self::parseRates($in['rates'] ?? [], $errors);
        if ($errors !== []) {
            return $errors;
        }

        $settings = [
            'site_name' => $siteName, 'site_tagline' => trim((string) ($in['site_tagline'] ?? '')), 'site_email' => $siteEmail,
            'site_phone' => $sitePhone, 'site_address' => trim((string) ($in['site_address'] ?? '')), 'base_url' => $baseUrl,
            'timezone' => $tz, 'app_env' => $env, 'seller_legal_name' => $legal, 'seller_state' => $state, 'seller_gstin' => $gstin,
            'otp_mode' => $otpMode, 'dummy_otp' => $otpMode === 'dummy' ? $dummy : '',
            'firebase_project_id' => trim((string) ($in['firebase_project_id'] ?? '')),
            'firebase_auth_domain' => trim((string) ($in['firebase_auth_domain'] ?? '')),
            'firebase_web_api_key' => trim((string) ($in['firebase_web_api_key'] ?? '')),
            'firebase_app_id' => trim((string) ($in['firebase_app_id'] ?? '')),
            'sms_webhook_url' => trim((string) ($in['sms_webhook_url'] ?? '')),
            'sms_webhook_token' => trim((string) ($in['sms_webhook_token'] ?? '')),
            'sms_sender_id' => trim((string) ($in['sms_sender_id'] ?? '')),
            'wallet_enabled' => $wallet ? '1' : '0', 'upi_enabled' => $upi ? '1' : '0', 'bank_enabled' => $bank ? '1' : '0', 'cod_enabled' => $cod ? '1' : '0',
            'upi_id' => trim((string) ($in['upi_id'] ?? '')), 'upi_number' => trim((string) ($in['upi_number'] ?? '')),
            'bank_name' => trim((string) ($in['bank_name'] ?? '')), 'bank_account_name' => trim((string) ($in['bank_account_name'] ?? '')),
            'bank_account_number' => trim((string) ($in['bank_account_number'] ?? '')), 'bank_ifsc' => strtoupper(trim((string) ($in['bank_ifsc'] ?? ''))),
        ];
        $pdo->beginTransaction();
        try {
            $up = $pdo->prepare('UPDATE settings SET setting_value = ? WHERE setting_key = ?');
            foreach ($settings as $k => $v) {
                $up->execute([$v, $k]);
            }
            $rateUp = $pdo->prepare('UPDATE shipping_rates SET prepaid_rate = ?, cod_rate = ? WHERE id = ?');
            foreach ($rates as $id => $r) {
                $rateUp->execute([$r['prepaid_rate'], $r['cod_rate'], $id]);
            }
            $pin = $pdo->prepare("INSERT INTO pincodes (pincode, zone_id, city, state, is_cod_available, status) VALUES (?, ?, ?, ?, ?, 'active')
                                  ON DUPLICATE KEY UPDATE zone_id = VALUES(zone_id), city = VALUES(city), state = VALUES(state), is_cod_available = VALUES(is_cod_available)");
            foreach ($pincodes as $p) {
                $pin->execute([$p['pincode'], $p['zone_id'], $p['city'], $p['state'], $p['cod'] ? 1 : 0]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        self::ensureAppSecret($pdo);
        self::updateConfig(['base_url' => $baseUrl, 'app_env' => $env]);
        return [];
    }

    /** Lines: "pincode,zone_id,cod(0|1),city,state" */
    public static function parseStarterPincodes(string $text, array &$errors): array
    {
        $out = [];
        foreach (preg_split('/\R/', trim($text)) ?: [] as $n => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = array_map('trim', explode(',', $line));
            if (count($parts) < 3 || !preg_match('/^[1-9]\d{5}$/', $parts[0]) || !in_array($parts[1], ['1', '2', '3'], true) || !in_array($parts[2], ['0', '1'], true)) {
                $errors['starter_pincodes'] = 'Line ' . ($n + 1) . ': use "pincode,zone(1-3),cod(0/1),city,state".';
                continue;
            }
            $out[] = ['pincode' => $parts[0], 'zone_id' => (int) $parts[1], 'cod' => $parts[2] === '1', 'city' => mb_substr($parts[3] ?? '', 0, 120) ?: null, 'state' => mb_substr($parts[4] ?? '', 0, 120) ?: null];
        }
        return $out;
    }

    private static function parseRates(mixed $rates, array &$errors): array
    {
        $out = [];
        if (!is_array($rates)) {
            return $out;
        }
        foreach ($rates as $id => $r) {
            if (!ctype_digit((string) $id) || !is_array($r)) {
                continue;
            }
            $pp = (string) ($r['prepaid_rate'] ?? '');
            $cr = (string) ($r['cod_rate'] ?? '');
            if (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $pp) || !preg_match('/^\d{1,6}(\.\d{1,2})?$/', $cr)) {
                $errors['rates'] = 'Shipping rates must be amounts like 60 or 60.00.';
                continue;
            }
            $out[(int) $id] = ['prepaid_rate' => $pp, 'cod_rate' => $cr];
        }
        return $out;
    }

    // ---- Step 6: verification + lock ---------------------------------------------------

    /** @return array<int,array{name:string,ok:bool,detail:string}> */
    public static function verify(PDO $pdo, bool $runHttpProbes = true): array
    {
        $checks = [];
        $add = static function (string $name, bool $ok, string $detail) use (&$checks): void {
            $checks[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
        };
        $add('Database configuration', Config::hasDatabase() && is_file(Config::configFile()), Config::configFile());
        $perm = @fileperms(Config::configFile());
        $add('Config file permissions', $perm !== false && (($perm & 0o077) === 0 || DIRECTORY_SEPARATOR === '\\'), $perm !== false ? sprintf('Mode %o', $perm & 0o777) : 'Missing');
        $m = new Migrator($pdo, MF_ROOT . '/database');
        $state = $m->inspect();
        $add('All 21 required tables', $state['missing_tables'] === [], $state['missing_tables'] === [] ? 'Present' : 'Missing: ' . implode(', ', $state['missing_tables']));
        foreach (Migrator::REQUIRED_TRIGGERS as $t) {
            $add("Trigger $t", $m->triggerExists($t), 'Append-only wallet ledger');
        }
        $failed = array_filter($state['migrations'], static fn ($r) => $r['status'] !== 'applied');
        $pending = $m->pendingMigrations();
        $add('Migrations applied', $state['state'] === 'installed' && $failed === [] && $pending === [],
            $failed !== [] ? 'Not applied: ' . implode(', ', array_keys($failed)) : ($pending !== [] ? 'Pending: ' . implode(', ', array_keys($pending)) : 'Schema version ' . $pdo->query("SELECT setting_value FROM settings WHERE setting_key='schema_version'")->fetchColumn()));
        $add('Administrator account', self::adminExists($pdo), 'At least one active admin with a password');
        $secret = (string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'app_secret_key'")->fetchColumn();
        $add('App secret', strlen($secret) >= 43, strlen($secret) >= 43 ? 'Generated (' . strlen($secret) . ' chars)' : 'Empty — complete step 5');
        $settings = $pdo->query('SELECT setting_key, setting_value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
        $seedKeys = [];
        preg_match_all("/^\('([a-z0-9_]+)',/m", (string) file_get_contents(MF_ROOT . '/database/seed.sql'), $mm);
        $seedKeys = $mm[1];
        $missingKeys = array_diff($seedKeys, array_keys($settings));
        $add('Required settings', $missingKeys === [], $missingKeys === [] ? count($seedKeys) . ' keys present' : 'Missing: ' . implode(', ', $missingKeys));
        \ManasFresh\Core\Settings::clearCache();
        $otpProblem = OtpService::configurationProblem((string) ($settings['otp_mode'] ?? 'disabled'), (string) ($settings['app_env'] ?? 'production'));
        if (($settings['otp_mode'] ?? '') === 'dummy' && ($settings['app_env'] ?? '') !== 'production' && !preg_match('/^\d{6}$/', (string) ($settings['dummy_otp'] ?? ''))) {
            $otpProblem = 'Dummy OTP must be 6 digits.';
        }
        $add('OTP configuration', $otpProblem === null, $otpProblem ?? ('Mode: ' . $settings['otp_mode']));
        $envMatch = ($settings['app_env'] ?? '') === Config::env();
        $add('Environment consistency', $envMatch, 'Config: ' . Config::env() . ', settings: ' . ($settings['app_env'] ?? '?'));
        $methods = array_filter(['wallet', 'upi', 'bank', 'cod'], static fn ($k) => ($settings[$k . '_enabled'] ?? '0') === '1');
        $add('Payment methods', $methods !== [], $methods !== [] ? 'Enabled: ' . implode(', ', $methods) : 'Enable at least one');
        $fallbacks = (int) $pdo->query("SELECT COUNT(*) FROM shipping_zones WHERE is_fallback = 1 AND status = 'active'")->fetchColumn();
        $add('Exactly one active fallback zone', $fallbacks === 1, "$fallbacks active fallback zone(s)");
        $add('Canonical BASE_URL', Config::baseUrl() !== '' && Config::baseUrl() === rtrim((string) ($settings['base_url'] ?? ''), '/'), Config::baseUrl() ?: 'Not set');
        if ($runHttpProbes) {
            foreach (self::httpProbes(Config::baseUrl()) as $p) {
                $checks[] = ['name' => $p['name'], 'ok' => $p['ok'] || $p['level'] === 'warning', 'detail' => $p['detail']];
            }
        }
        return $checks;
    }

    /**
     * Writes install.lock atomically. Concurrent attempts are serialized with flock(); only the first succeeds.
     * @return bool true when this call completed the installation
     */
    public static function finalize(PDO $pdo, string $setupTokenSha256, bool $runHttpProbes = true): bool
    {
        $mutex = Config::privateDir() . '/install.mutex';
        $fh = fopen($mutex, 'c');
        if ($fh === false) {
            throw new MigrationException('Cannot open the install mutex in ' . Config::privateDir());
        }
        try {
            if (!flock($fh, LOCK_EX)) {
                throw new MigrationException('Could not acquire the install mutex.');
            }
            if (is_file(Config::installLockFile())) {
                return false;
            }
            foreach (self::verify($pdo, $runHttpProbes) as $c) {
                if (!$c['ok']) {
                    throw new MigrationException('Verification failed: ' . $c['name'] . ' — ' . $c['detail']);
                }
            }
            $version = (string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key='schema_version'")->fetchColumn();
            self::atomicWrite(Config::installLockFile(), json_encode([
                'installed_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'app_version' => MF_VERSION,
                'schema_version' => $version,
                'setup_token_sha256' => $setupTokenSha256,
            ], JSON_PRETTY_PRINT), 0600);
            if (is_file(Config::setupTokenFile())) {
                @unlink(Config::setupTokenFile());
            }
            return true;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
