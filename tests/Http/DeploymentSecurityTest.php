<?php

declare(strict_types=1);

namespace ManasFresh\Tests\Http;

use ManasFresh\Core\Config;
use ManasFresh\Install\Installer;

final class DeploymentSecurityTest extends HttpTestCase
{
    public static function protectedPaths(): array
    {
        return [
            ['database/schema.sql'], ['database/seed.sql'], ['database/reset.sql'], ['database/migrations/0003_otp_provider_and_retention_settings.sql'],
            ['includes/bootstrap.php'], ['includes/Core/Config.php'], ['config/config.example.php'], ['storage/logs/'], ['storage/private/'],
            ['storage/private/config.php'], ['storage/private/install.lock'], ['composer.json'], ['composer.lock'], ['phpunit.xml'], ['.env.example'],
            ['.htaccess'], ['README.md'], ['vendor/autoload.php'], ['tests/bootstrap.php'], ['bin/install-cli.php'], ['app/pubspec.yaml'], ['.github/workflows/ci.yml'],
            ['uploads/images/products/'], ['uploads/.htaccess'],
        ];
    }

    /** @dataProvider protectedPaths */
    public function testPrivateFilesAreNotDownloadable(string $path): void
    {
        foreach (['', 'shop/nested/'] as $prefix) {
            $r = $this->client()->get($prefix . $path);
            self::assertContains($r['status'], [403, 404], "/$prefix$path returned {$r['status']}");
            self::assertStringNotContainsString('CREATE TABLE', $r['body']);
            self::assertStringNotContainsString('<?php', $r['body']);
        }
    }

    public function testLogsLocksAndUploadedScriptsAreBlocked(): void
    {
        $log = Config::logDir();
        @mkdir($log, 0750, true);
        file_put_contents(MF_ROOT . '/storage/logs/app-probe.log', 'SECRET-LOG-LINE');
        file_put_contents(MF_ROOT . '/storage/private/install.lock', '{"probe":true}');
        file_put_contents(MF_ROOT . '/uploads/images/products/evil.php', '<?php echo "EXECUTED";');
        file_put_contents(MF_ROOT . '/uploads/images/products/x.svg', '<svg onload="alert(1)"/>');
        try {
            foreach (['storage/logs/app-probe.log', 'storage/private/install.lock', 'uploads/images/products/evil.php', 'uploads/images/products/x.svg'] as $p) {
                $r = $this->client()->get($p);
                self::assertContains($r['status'], [403, 404], "$p → {$r['status']}");
                self::assertStringNotContainsString('EXECUTED', $r['body']);
                self::assertStringNotContainsString('SECRET-LOG-LINE', $r['body']);
            }
            // A legitimately named image is served with nosniff.
            $name = str_repeat('a', 32) . '.png';
            copy(self::pngFile(), MF_ROOT . '/uploads/images/products/' . $name);
            $r = $this->client()->get('uploads/images/products/' . $name);
            self::assertSame(200, $r['status']);
            self::assertSame('nosniff', $r['headers']['x-content-type-options'] ?? null);
            @unlink(MF_ROOT . '/uploads/images/products/' . $name);
        } finally {
            @unlink(MF_ROOT . '/storage/logs/app-probe.log');
            @unlink(MF_ROOT . '/storage/private/install.lock');
            @unlink(MF_ROOT . '/uploads/images/products/evil.php');
            @unlink(MF_ROOT . '/uploads/images/products/x.svg');
        }
    }

    public function testInstallerIs404AfterInstallationAndProbesPass(): void
    {
        $c = $this->client();
        self::assertSame(404, $c->get('install/index.php')['status']);
        self::assertSame(404, $c->get('install/index.php', ['query' => ['probe' => 'auth']])['status']);
        self::assertSame(404, $c->get('install/reset.php')['status']);
        // While an admin has enabled maintenance access, the server-side probes run end-to-end.
        Installer::enable(self::$env['admin_id'], 'upgrade', 2);
        try {
            self::assertSame(200, $c->get('install/index.php')['status']);
            $probes = Installer::httpProbes(self::$base);
            foreach ($probes as $p) {
                self::assertTrue($p['ok'], $p['name'] . ': ' . $p['detail']);
            }
            self::assertSame(404, $c->get('install/reset.php')['status'], 'reset needs reset mode');
        } finally {
            Installer::disable();
        }
        self::assertSame(404, $c->get('install/index.php')['status']);
    }

    public function testStorefrontPagesRenderWithSecurityHeaders(): void
    {
        $c = $this->client();
        foreach (['', 'categories.php', 'products.php', 'product.php?slug=organic-honey-500g', 'cart.php', 'login.php', 'blogs.php', 'about.php', 'maintenance.php', 'admin/login.php'] as $p) {
            $r = $c->get($p);
            self::assertSame(200, $r['status'], "/$p");
            self::assertStringContainsString("frame-ancestors 'none'", $r['headers']['content-security-policy'] ?? '', "/$p");
            self::assertSame('DENY', $r['headers']['x-frame-options'] ?? null);
            self::assertStringNotContainsString('Fatal error', $r['body']);
            self::assertStringNotContainsString('Warning:', $r['body']);
        }
        self::assertSame(404, $c->get('product.php?slug=draft-product')['status']);
        self::assertSame(422, $c->get('products.php?sort=bogus')['status']);
        $p = $c->get('product.php?slug=organic-honey-500g');
        self::assertStringContainsString('₹449.00', $p['body']);
        self::assertStringContainsString('href="' . self::$base . '/cart.php"', $p['body']);
        self::assertMatchesRegularExpression('/MFSESS=[^;]+; .*path=\//i', $this->cookieHeader($c, ''));
    }

    public function testNestedSubdirectoryDeployment(): void
    {
        $sub = self::$base . '/shop/nested';
        Installer::updateConfig(['base_url' => $sub]);
        $this->setSetting('base_url', $sub);
        try {
            $c = new \ManasFresh\Tests\Support\HttpClient($sub);
            $home = $c->get('');
            self::assertSame(200, $home['status']);
            self::assertStringContainsString('href="' . $sub . '/products.php"', $home['body']);
            self::assertStringContainsString('content="' . $sub . '"', $home['body']);
            self::assertStringContainsString($sub . '/assets/css/app.css', $home['body']);
            self::assertMatchesRegularExpression('#MFSESS=[^;]+;.*path=/shop/nested/#i', $this->cookieHeader($c, ''));
            $api = $c->get('api/catalog/products.php');
            self::assertSame(200, $api['status']);
            self::assertStringStartsWith($sub . '/uploads/', (string) ($api['json']['data']['items'][0]['image_url'] ?? $sub . '/uploads/'));
            [$tok] = $this->appLoginAt($c, '9876500090');
            self::assertSame(200, $c->get('api/cart/index.php', ['headers' => $this->bearer($tok)])['status']);
            $login = $c->get('user/profile.php');
            self::assertSame(303, $login['status']);
            self::assertStringStartsWith($sub . '/login.php', $login['headers']['location'] ?? '');
            self::assertContains($c->get('database/schema.sql')['status'], [403, 404]);
        } finally {
            Installer::updateConfig(['base_url' => self::$base]);
            $this->setSetting('base_url', self::$base);
        }
    }

    private function appLoginAt(\ManasFresh\Tests\Support\HttpClient $c, string $phone): array
    {
        $r = $c->post('api/auth/request-otp.php', ['json' => ['phone' => $phone, 'purpose' => 'login']]);
        $v = $c->post('api/auth/verify-otp.php', ['json' => ['challenge_id' => $r['json']['data']['challenge_id'], 'phone' => $phone, 'otp' => '123456']]);
        return [$v['json']['data']['access_token']];
    }

    private function cookieHeader(\ManasFresh\Tests\Support\HttpClient $c, string $path): string
    {
        $ch = curl_init($c->base . '/' . $path);
        $set = '';
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$set) {
            if (stripos($line, 'Set-Cookie:') === 0) {
                $set .= $line;
            }
            return strlen($line);
        }]);
        curl_exec($ch);
        curl_close($ch);
        return $set;
    }
}
