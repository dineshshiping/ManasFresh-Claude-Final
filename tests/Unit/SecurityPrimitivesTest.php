<?php

declare(strict_types=1);

namespace ManasFresh\Tests\Unit;

use ManasFresh\Core\Config;
use ManasFresh\Core\Logger;
use ManasFresh\Core\Phone;
use ManasFresh\Core\Request;
use ManasFresh\Install\SqlSplitter;
use ManasFresh\Services\HtmlSanitizer;
use ManasFresh\Services\UploadService;
use PHPUnit\Framework\TestCase;

final class SecurityPrimitivesTest extends TestCase
{
    public function testPhoneNormalization(): void
    {
        self::assertSame('+919876543210', Phone::normalize('9876543210'));
        self::assertSame('+919876543210', Phone::normalize('09876543210'));
        self::assertSame('+919876543210', Phone::normalize('+91 98765-43210'));
        self::assertSame('+14155552671', Phone::normalize('+1 (415) 555-2671'));
        self::assertNull(Phone::normalize('12345'));
        self::assertNull(Phone::normalize('+911234567890')); // Indian numbers must start 6-9
        self::assertNull(Phone::normalize('abc9876543210'));
        self::assertLessThanOrEqual(16, strlen((string) Phone::normalize('+123456789012345')));
    }

    public function testBaseUrlValidation(): void
    {
        self::assertSame('https://shop.example.com/store/sub', Config::validateBaseUrl('https://Shop.Example.com/store/sub/', true));
        self::assertSame('http://127.0.0.1:8080', Config::validateBaseUrl('http://127.0.0.1:8080', false));
        foreach (['ftp://x.com', 'https://user:pw@x.com', 'https://x.com/?a=1', 'https://x.com/#f', 'https:///nohost', 'https://x.com/a b'] as $bad) {
            try {
                Config::validateBaseUrl($bad, false);
                self::fail("Accepted $bad");
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        Config::validateBaseUrl('http://shop.example.com', true);
    }

    public function testTrustedProxyIpResolution(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';
        Config::reset(['trusted_proxies' => [], 'db' => []]);
        self::assertSame('203.0.113.9', Request::clientIp(), 'XFF ignored without trusted proxies');
        Config::reset(['trusted_proxies' => ['203.0.113.0/24'], 'db' => []]);
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7, 203.0.113.5';
        self::assertSame('198.51.100.7', Request::clientIp(), 'right-most untrusted hop');
        self::assertTrue(Request::ipMatches('10.1.2.3', '10.0.0.0/8'));
        self::assertFalse(Request::ipMatches('11.1.2.3', '10.0.0.0/8'));
        self::assertTrue(Request::ipMatches('2001:db8::1', '2001:db8::/32'));
        unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['REMOTE_ADDR']);
        Config::reset();
    }

    public function testSanitizerRemovesActiveContent(): void
    {
        $dirty = '<p onclick="x()">Hi <script>alert(1)</script><a href="javascript:alert(1)">x</a><a href="https://ok.example/">ok</a>'
            . '<img src="x" onerror="alert(1)"><iframe src="https://evil"></iframe><svg><script>1</script></svg><style>p{}</style><b>bold</b></p>';
        $clean = HtmlSanitizer::clean($dirty);
        foreach (['<script', 'onclick', 'onerror', 'javascript:', '<iframe', '<svg', '<style'] as $bad) {
            self::assertStringNotContainsStringIgnoringCase($bad, $clean);
        }
        self::assertStringContainsString('href="https://ok.example/"', $clean);
        self::assertStringContainsString('rel="nofollow noopener noreferrer"', $clean);
        self::assertStringContainsString('<b>bold</b>', $clean);
    }

    public function testUploadNameAndPolyglotChecks(): void
    {
        self::assertTrue(UploadService::isSafeOriginalName('photo.JPG'));
        self::assertTrue(UploadService::isSafeOriginalName('my.holiday.photo.png'));
        self::assertFalse(UploadService::isSafeOriginalName('shell.php.jpg'));
        self::assertFalse(UploadService::isSafeOriginalName('x.html.png'));
        self::assertFalse(UploadService::isSafeOriginalName('image.svg'));
        self::assertFalse(UploadService::isSafeOriginalName('noext'));
        self::assertFalse(UploadService::isSafeOriginalName("a/b.jpg"));
        self::assertTrue(UploadService::looksLikePolyglot("\xFF\xD8\xFF<?php system(\$_GET[1]);"));
        self::assertTrue(UploadService::looksLikePolyglot('GIF89a<script>'));
        self::assertFalse(UploadService::looksLikePolyglot("\x89PNG\r\n\x1a\n binary"));
    }

    public function testImageValidationReencodesAndRejectsFakes(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mfimg');
        $img = imagecreatetruecolor(40, 30);
        imagepng($img, $tmp);
        $v = UploadService::validateImage(['name' => 'ok.png', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)], 'file', false);
        self::assertSame('image/png', $v['mime']);
        $bytes = UploadService::encode($v['image'], $v['mime']);
        self::assertStringStartsWith("\x89PNG", $bytes);

        file_put_contents($tmp, "<?php echo 'x';");
        try {
            UploadService::validateImage(['name' => 'fake.jpg', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)], 'file', false);
            self::fail('Fake image accepted');
        } catch (\ManasFresh\Core\ApiException $e) {
            self::assertSame(422, $e->status);
        }
        file_put_contents($tmp, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        try {
            UploadService::validateImage(['name' => 'x.png', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)], 'file', false);
            self::fail('SVG accepted');
        } catch (\ManasFresh\Core\ApiException $e) {
            self::assertSame(422, $e->status);
        }
        // Valid JPEG header + PHP payload appended (polyglot)
        $jpg = tempnam(sys_get_temp_dir(), 'mfjpg');
        imagejpeg(imagecreatetruecolor(20, 20), $jpg);
        file_put_contents($jpg, file_get_contents($jpg) . '<?php system($_GET["c"]); ?>');
        try {
            UploadService::validateImage(['name' => 'p.jpg', 'tmp_name' => $jpg, 'error' => UPLOAD_ERR_OK, 'size' => filesize($jpg)], 'file', false);
            self::fail('Polyglot accepted');
        } catch (\ManasFresh\Core\ApiException $e) {
            self::assertSame(422, $e->status);
        }
        @unlink($tmp);
        @unlink($jpg);
    }

    public function testSqlSplitterHandlesQuotesAndComments(): void
    {
        $sql = "-- comment; here\nINSERT INTO t VALUES ('a;b', \"c\"\"d\", `e;`);\n/* block; */ CREATE TABLE `x` (id INT);\nCREATE TRIGGER `t1` BEFORE UPDATE ON `x` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no; way';";
        $parts = SqlSplitter::split($sql);
        self::assertCount(3, $parts);
        self::assertStringContainsString("'a;b'", $parts[0]);
        self::assertSame(['type' => 'table', 'name' => 'x'], SqlSplitter::target($parts[1]));
        self::assertSame(['type' => 'trigger', 'name' => 't1'], SqlSplitter::target($parts[2]));
        self::assertCount(23, SqlSplitter::split((string) file_get_contents(MF_ROOT . '/database/schema.sql')));
    }

    public function testLoggerRedactsSecrets(): void
    {
        $r = Logger::redact(['password' => 'x', 'nested' => ['access_token' => 'y', 'otp' => '123456', 'ok' => 'v'], 'msg' => 'Authorization: Bearer abc.def-ghi']);
        self::assertSame('[REDACTED]', $r['password']);
        self::assertSame('[REDACTED]', $r['nested']['access_token']);
        self::assertSame('[REDACTED]', $r['nested']['otp']);
        self::assertSame('v', $r['nested']['ok']);
        self::assertStringNotContainsString('abc.def', $r['msg']);
    }
}
