<?php

declare(strict_types=1);

namespace ManasFresh\Tests\Integration;

use Firebase\JWT\JWT;
use ManasFresh\Core\ApiException;
use ManasFresh\Core\Config;
use ManasFresh\Core\Money;
use ManasFresh\Services\FirebaseVerifier;
use ManasFresh\Services\OtpService;
use ManasFresh\Services\TokenService;
use ManasFresh\Services\UserService;
use ManasFresh\Services\WalletService;
use ManasFresh\Tests\Support\TestDb;

final class AuthAndWalletTest extends DbTestCase
{
    public function testOtpChallengeLifecycle(): void
    {
        $c = OtpService::request('9811100001', 'login', null, '10.0.0.1');
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $c['challenge_id']);
        $row = static::$pdo->query("SELECT * FROM otp_attempts WHERE challenge_id = '{$c['challenge_id']}'")->fetch();
        self::assertSame('+919811100001', $row['phone']);
        self::assertStringNotContainsString('123456', $row['otp_hash']);
        self::assertTrue(str_starts_with($row['otp_hash'], '$2y$') || str_starts_with($row['otp_hash'], '$argon'));
        // Wrong OTP increments attempts (persisted), right OTP consumes once.
        try {
            OtpService::verify($c['challenge_id'], '+919811100001', '000000', ['login']);
            self::fail('Wrong OTP accepted');
        } catch (ApiException $e) {
            self::assertSame('OTP_INVALID', $e->errorCode);
        }
        self::assertSame(1, (int) $this->val('SELECT verify_attempts FROM otp_attempts WHERE challenge_id = ?', [$c['challenge_id']]));
        OtpService::verify($c['challenge_id'], '9811100001', '123456', ['login']);
        try {
            OtpService::verify($c['challenge_id'], '9811100001', '123456', ['login']);
            self::fail('Replay accepted');
        } catch (ApiException $e) {
            self::assertSame(409, $e->status);
        }
        // New request invalidates older unverified challenge for same phone/purpose.
        $a = OtpService::request('9811100002', 'login', null, '10.0.0.1');
        $b = OtpService::request('9811100002', 'login', null, '10.0.0.1');
        try {
            OtpService::verify($a['challenge_id'], '9811100002', '123456', ['login']);
            self::fail('Superseded challenge accepted');
        } catch (ApiException $e) {
            self::assertSame('OTP_EXPIRED', $e->errorCode);
        }
        OtpService::verify($b['challenge_id'], '9811100002', '123456', ['login']);
        // Max attempts
        $m = OtpService::request('9811100003', 'login', null, '10.0.0.1');
        for ($i = 0; $i < 5; $i++) {
            try {
                OtpService::verify($m['challenge_id'], '9811100003', '999999', ['login']);
            } catch (ApiException) {
            }
        }
        try {
            OtpService::verify($m['challenge_id'], '9811100003', '123456', ['login']);
            self::fail('Locked challenge accepted');
        } catch (ApiException $e) {
            self::assertSame(429, $e->status);
        }
        // Purpose mismatch
        $p = OtpService::request('9811100004', 'login', null, '10.0.0.1');
        $this->expectException(ApiException::class);
        OtpService::verify($p['challenge_id'], '9811100004', '123456', ['change_phone'], 1);
    }

    public function testRateLimitsPerPhoneIpAndCooldown(): void
    {
        $this->setSetting('otp_max_per_phone_per_hour', '2');
        $this->setSetting('otp_max_per_ip_per_hour', '3');
        OtpService::request('9822200001', 'login', null, '10.9.9.9');
        OtpService::request('9822200001', 'login', null, '10.9.9.9');
        try {
            OtpService::request('9822200001', 'login', null, '10.9.9.8');
            self::fail('Phone limit not enforced');
        } catch (ApiException $e) {
            self::assertSame(429, $e->status);
        }
        OtpService::request('9822200002', 'login', null, '10.9.9.9');
        try {
            OtpService::request('9822200003', 'login', null, '10.9.9.9');
            self::fail('IP limit not enforced');
        } catch (ApiException $e) {
            self::assertSame(429, $e->status);
        }
        $this->setSetting('otp_max_per_phone_per_hour', '100');
        $this->setSetting('otp_max_per_ip_per_hour', '100');
        $this->setSetting('otp_resend_cooldown_seconds', '60');
        OtpService::request('9822200009', 'login', null, '10.1.1.1');
        try {
            OtpService::request('9822200009', 'login', null, '10.1.1.1');
            self::fail('Cooldown not enforced');
        } catch (ApiException $e) {
            self::assertSame('OTP_COOLDOWN', $e->errorCode);
        }
        $this->setSetting('otp_resend_cooldown_seconds', '0');
    }

    public function testDummyModeRefusedInProduction(): void
    {
        self::assertNull(OtpService::configurationProblem('dummy', 'development'));
        self::assertNotNull(OtpService::configurationProblem('dummy', 'production'));
        Config::reset(['db' => \ManasFresh\Core\Config::get('db'), 'app_env' => 'production', 'base_url' => 'https://x.example']);
        try {
            OtpService::request('9833300001', 'login', null, '10.0.0.1');
            self::fail('Dummy OTP issued in production');
        } catch (ApiException $e) {
            self::assertSame(503, $e->status);
        } finally {
            Config::reset();
        }
    }

    public function testFirstLoginAutoCreatesCustomerAndTokensAreHashed(): void
    {
        $u = UserService::findOrCreateByPhone('+919844400001');
        self::assertNull($u['name']);
        self::assertSame(0, (int) $u['is_admin']);
        $again = UserService::findOrCreateByPhone('+919844400001');
        self::assertSame($u['id'], $again['id']);
        $t1 = TokenService::issue((int) $u['id'], 'phone A');
        $t2 = TokenService::issue((int) $u['id'], 'phone B');
        self::assertGreaterThanOrEqual(43, strlen($t1['token']));
        self::assertSame(0, (int) $this->val('SELECT COUNT(*) FROM access_tokens WHERE token_hash = ?', [$t1['token']]), 'raw token never stored');
        self::assertSame(1, (int) $this->val('SELECT COUNT(*) FROM access_tokens WHERE token_hash = ?', [hash('sha256', $t1['token'])]));
        self::assertNotNull(TokenService::validate($t1['token']));
        TokenService::revoke($t1['id']);
        self::assertNull(TokenService::validate($t1['token']));
        self::assertNotNull(TokenService::validate($t2['token']));
        // Phone change revokes all tokens and enforces uniqueness.
        $other = UserService::findOrCreateByPhone('+919844400002');
        try {
            UserService::changePhone((int) $u['id'], '+919844400002');
            self::fail('Duplicate phone accepted');
        } catch (ApiException $e) {
            self::assertSame('PHONE_IN_USE', $e->errorCode);
        }
        $c = OtpService::request('9844400003', 'change_phone', (int) $u['id'], '10.0.0.2');
        try {
            OtpService::verify($c['challenge_id'], '9844400003', '123456', ['change_phone'], (int) $other['id']);
            self::fail('Challenge usable by another user');
        } catch (ApiException $e) {
            self::assertSame('OTP_INVALID', $e->errorCode);
        }
        OtpService::verify($c['challenge_id'], '9844400003', '123456', ['change_phone'], (int) $u['id']);
        UserService::changePhone((int) $u['id'], '+919844400003');
        self::assertNull(TokenService::validate($t2['token']));
        // Blocked accounts cannot sign in.
        static::$pdo->exec("UPDATE users SET status = 'blocked' WHERE id = " . (int) $other['id']);
        $this->expectException(ApiException::class);
        UserService::findOrCreateByPhone('+919844400002');
    }

    public function testWalletRechargeApprovalIsExactlyOnce(): void
    {
        $uid = TestDb::customer(static::$pdo, '+919855500001');
        $req = WalletService::createRequest($uid, 50000, 'UTR999', '2026/12/' . str_repeat('d', 32) . '.png', hash('sha256', 'wr-1'));
        $admin = $this->admin();
        WalletService::approveRequest((int) $req['id'], $admin, 'ok');
        try {
            WalletService::approveRequest((int) $req['id'], $admin, 'again');
            self::fail('Double approval');
        } catch (ApiException $e) {
            self::assertSame(409, $e->status);
        }
        self::assertSame('500.00', $this->val('SELECT wallet_balance FROM users WHERE id = ?', [$uid]));
        self::assertSame(1, (int) $this->val('SELECT COUNT(*) FROM wallet_transactions WHERE wallet_request_id = ?', [$req['id']]));
        // Same operation key twice is idempotent; conflicting details → 409.
        $k = hash('sha256', 'manual-op-x');
        WalletService::apply($uid, 'credit', 1000, $k, 'bonus');
        WalletService::apply($uid, 'credit', 1000, $k, 'bonus');
        self::assertSame('510.00', $this->val('SELECT wallet_balance FROM users WHERE id = ?', [$uid]));
        try {
            WalletService::apply($uid, 'credit', 2000, $k, 'bonus');
            self::fail('Conflicting op accepted');
        } catch (ApiException $e) {
            self::assertSame('OPERATION_KEY_CONFLICT', $e->errorCode);
        }
        try {
            WalletService::apply($uid, 'debit', 999999, hash('sha256', 'too-much'), 'x');
            self::fail('Overdraft');
        } catch (ApiException $e) {
            self::assertSame('INSUFFICIENT_WALLET_BALANCE', $e->errorCode);
        }
        // Ledger reconciliation: cached balance equals credits − debits for every user.
        foreach (WalletService::reconciliation() as $r) {
            self::assertSame(0, (int) $r['mismatch'], json_encode($r));
        }
        // Rejection requires reason and is final.
        $req2 = WalletService::createRequest($uid, 20000, null, '2026/12/' . str_repeat('e', 32) . '.png', hash('sha256', 'wr-2'));
        WalletService::rejectRequest((int) $req2['id'], $admin, 'Amount not received');
        $this->expectException(ApiException::class);
        WalletService::approveRequest((int) $req2['id'], $admin, null);
    }

    public function testRechargeAmountLimits(): void
    {
        self::assertSame(10000, WalletService::validateRechargeAmount('100'));
        foreach (['99.99', '100000.01', '-5', 'abc', '1.234'] as $bad) {
            try {
                WalletService::validateRechargeAmount($bad);
                self::fail("Accepted $bad");
            } catch (ApiException $e) {
                self::assertSame(422, $e->status);
            }
        }
    }

    public function testFirebaseTokenVerification(): void
    {
        $this->setSetting('otp_mode', 'firebase');
        $this->setSetting('firebase_project_id', 'mf-test-project');
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'securetoken.test'], $key);
        openssl_x509_export(openssl_csr_sign($csr, null, $key, 1), $certPem);
        openssl_pkey_export($key, $privPem);
        @mkdir(Config::cacheDir(), 0750, true);
        $cache = Config::cacheDir() . '/firebase-certs.json';
        $backup = is_file($cache) ? file_get_contents($cache) : null;
        file_put_contents($cache, json_encode(['expires_at' => time() + 600, 'certs' => ['kid-1' => $certPem]]));
        $now = time();
        $claims = ['iss' => 'https://securetoken.google.com/mf-test-project', 'aud' => 'mf-test-project', 'iat' => $now, 'exp' => $now + 3600, 'auth_time' => $now - 10, 'sub' => 'uid-123', 'phone_number' => '+919866600001'];
        try {
            $ok = FirebaseVerifier::verify(JWT::encode($claims, $privPem, 'RS256', 'kid-1'));
            self::assertSame('+919866600001', $ok['phone']);
            foreach ([['aud' => 'other'], ['iss' => 'https://evil'], ['exp' => $now - 3600], ['phone_number' => null], ['sub' => ''], ['auth_time' => $now - 7200]] as $bad) {
                try {
                    FirebaseVerifier::verify(JWT::encode(array_filter(array_merge($claims, $bad), static fn ($v) => $v !== null), $privPem, 'RS256', 'kid-1'));
                    self::fail('Accepted bad token: ' . json_encode($bad));
                } catch (ApiException $e) {
                    self::assertSame(401, $e->status);
                }
            }
            // Tampered signature
            $t = JWT::encode($claims, $privPem, 'RS256', 'kid-1');
            $parts = explode('.', $t);
            $parts[1] = rtrim(strtr(base64_encode(json_encode(array_merge($claims, ['phone_number' => '+919866600099']))), '+/', '-_'), '=');
            try {
                FirebaseVerifier::verify(implode('.', $parts));
                self::fail('Tampered token accepted');
            } catch (ApiException $e) {
                self::assertSame(401, $e->status);
            }
        } finally {
            $backup !== null ? file_put_contents($cache, $backup) : @unlink($cache);
            $this->setSetting('otp_mode', 'dummy');
        }
    }

    public function testMoneyColumnsStayExact(): void
    {
        self::assertSame(Money::toPaise('0.10') + Money::toPaise('0.20'), Money::toPaise('0.30'));
    }
}
