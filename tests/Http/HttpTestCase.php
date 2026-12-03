<?php

declare(strict_types=1);

namespace ManasFresh\Tests\Http;

use ManasFresh\Core\Config;
use ManasFresh\Core\Database;
use ManasFresh\Core\Settings;
use ManasFresh\Install\Installer;
use ManasFresh\Tests\Support\HttpClient;
use ManasFresh\Tests\Support\TestDb;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * HTTP tests run against Apache + PHP-FPM (tests/tools/apache-harness.sh) so .htaccess rules are real.
 * Required env: MF_TEST_BASE_URL (e.g. http://127.0.0.1:18090) and the web server's PHP must use
 * MANASFRESH_PRIVATE_DIR=tests/.artifacts/private-mf_test_http.
 */
abstract class HttpTestCase extends TestCase
{
    protected static string $base;
    protected static PDO $pdo;
    protected static array $env;
    private static bool $installed = false;

    public static function setUpBeforeClass(): void
    {
        $base = getenv('MF_TEST_BASE_URL');
        if (!$base || !TestDb::available()) {
            self::markTestSkipped('Set MF_TEST_BASE_URL and MF_TEST_DB_* and start tests/tools/apache-harness.sh.');
        }
        self::$base = rtrim($base, '/');
        if (!self::$installed) {
            self::$env = TestDb::install('mf_test_http', ['base_url' => self::$base]);
            self::$pdo = self::$env['pdo'];
            Installer::finalize(self::$pdo, hash('sha256', 'http-suite'), false);
            self::$installed = true;
        }
        Database::setPdo(self::$pdo);
        putenv('MANASFRESH_PRIVATE_DIR=' . self::$env['private']);
        Config::reset();
    }

    protected function setUp(): void
    {
        Database::setPdo(self::$pdo);
        putenv('MANASFRESH_PRIVATE_DIR=' . self::$env['private']);
        Config::reset();
        Settings::clearCache();
    }

    protected function client(): HttpClient
    {
        return new HttpClient(self::$base);
    }

    protected function setSetting(string $k, string $v): void
    {
        self::$pdo->prepare('UPDATE settings SET setting_value = ? WHERE setting_key = ?')->execute([$v, $k]);
    }

    /** Signs in via the public OTP API (dummy OTP) and returns [token, user]. */
    protected function appLogin(string $phone): array
    {
        $c = $this->client();
        $r = $c->post('api/auth/request-otp.php', ['json' => ['phone' => $phone, 'purpose' => 'login']]);
        self::assertSame(200, $r['status'], $r['body']);
        $v = $c->post('api/auth/verify-otp.php', ['json' => ['challenge_id' => $r['json']['data']['challenge_id'], 'phone' => $phone, 'otp' => '123456', 'device_name' => 'phpunit']]);
        self::assertSame(200, $v['status'], $v['body']);
        return [$v['json']['data']['access_token'], $v['json']['data']['user']];
    }

    protected function bearer(string $token): array
    {
        return ['Authorization: Bearer ' . $token];
    }

    protected function assertEnvelope(array $r, bool $success): void
    {
        self::assertNotNull($r['json'], 'JSON body expected: ' . substr($r['body'], 0, 300));
        self::assertSame(['success', 'message', 'data', 'error_code'], array_slice(array_keys($r['json']), 0, 4));
        self::assertSame($success, $r['json']['success']);
        self::assertIsString($r['json']['message']);
        if ($success) {
            self::assertNull($r['json']['error_code']);
        } else {
            self::assertNull($r['json']['data']);
            self::assertMatchesRegularExpression('/^[A-Z_]+$/', (string) $r['json']['error_code']);
        }
        self::assertStringStartsWith('application/json', $r['headers']['content-type'] ?? '');
    }

    protected static function pngFile(): string
    {
        $f = tempnam(sys_get_temp_dir(), 'mfpng') . '.png';
        $img = imagecreatetruecolor(64, 48);
        imagefill($img, 0, 0, imagecolorallocate($img, 40, 160, 60));
        imagepng($img, $f);
        return $f;
    }
}
