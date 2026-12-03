<?php

declare(strict_types=1);

namespace ManasFresh\Tests\Http;

final class ApiContractTest extends HttpTestCase
{
    public function testPublicSettingsAllowlistNeverLeaksSecrets(): void
    {
        $this->setSetting('smtp_password', 'smtp-secret-value');
        $this->setSetting('sms_webhook_token', 'sms-secret-value');
        $r = $this->client()->get('api/init/settings.php');
        self::assertSame(200, $r['status']);
        $this->assertEnvelope($r, true);
        $d = $r['json']['data'];
        foreach (['app_secret_key', 'dummy_otp', 'smtp_password', 'smtp_username', 'sms_webhook_token', 'sms_webhook_url', 'firebase_api_key', 'bank_account_number', 'bank_ifsc', 'upi_id', 'seller_gstin', 'app_env'] as $k) {
            self::assertArrayNotHasKey($k, $d, "Leaked $k");
        }
        $secret = (string) self::$pdo->query("SELECT setting_value FROM settings WHERE setting_key='app_secret_key'")->fetchColumn();
        self::assertStringNotContainsString($secret, $r['body']);
        self::assertStringNotContainsString('smtp-secret-value', $r['body']);
        self::assertStringNotContainsString('123456', $r['body']);
        self::assertSame('INR', $d['currency']);
        self::assertIsBool($d['maintenance_mode']);
        // Security headers
        self::assertSame('nosniff', $r['headers']['x-content-type-options'] ?? null);
        self::assertSame('DENY', $r['headers']['x-frame-options'] ?? null);
        self::assertStringContainsString("default-src 'none'", $r['headers']['content-security-policy'] ?? '');
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $r['headers']['x-request-id'] ?? '');
    }

    public function testMethodContentTypeAndValidationErrors(): void
    {
        $c = $this->client();
        $r = $c->post('api/catalog/products.php', ['json' => []]);
        self::assertSame(405, $r['status']);
        $this->assertEnvelope($r, false);
        self::assertSame('METHOD_NOT_ALLOWED', $r['json']['error_code']);
        $r = $c->post('api/auth/request-otp.php', ['raw' => 'phone=1', 'headers' => ['Content-Type: application/x-www-form-urlencoded']]);
        self::assertSame(415, $r['status']);
        $r = $c->post('api/auth/request-otp.php', ['raw' => '{bad json', 'headers' => ['Content-Type: application/json']]);
        self::assertSame(400, $r['status']);
        self::assertSame('INVALID_JSON', $r['json']['error_code']);
        $r = $c->get('api/catalog/products.php', ['query' => ['sort' => 'random']]);
        self::assertSame(422, $r['status']);
        self::assertArrayHasKey('sort', $r['json']['errors']);
        $r = $c->get('api/catalog/products.php', ['query' => ['hack' => '1']]);
        self::assertSame(422, $r['status']);
        $r = $c->get('api/catalog/products.php', ['query' => ['page_size' => '101']]);
        self::assertSame(422, $r['status']);
        $r = $c->get('api/catalog/products.php', ['query' => ['q' => str_repeat('a', 101)]]);
        self::assertSame(422, $r['status']);
        $r = $c->get('api/catalog/product.php', ['query' => ['id' => '999999']]);
        self::assertSame(404, $r['status']);
        $r = $c->get('api/catalog/product.php', ['query' => ['id' => '5']]); // draft
        self::assertSame(404, $r['status']);
        self::assertStringNotContainsString('SQLSTATE', $r['body']);
    }

    public function testListingPaginationSearchAndMoneyFormat(): void
    {
        $c = $this->client();
        $r = $c->get('api/catalog/products.php', ['query' => ['page_size' => '2', 'sort' => 'price_asc']]);
        $this->assertEnvelope($r, true);
        $d = $r['json']['data'];
        foreach (['items', 'page', 'page_size', 'total', 'total_pages'] as $k) {
            self::assertArrayHasKey($k, $d);
        }
        self::assertSame(2, $d['page_size']);
        self::assertSame(4, $d['total']); // draft excluded
        self::assertSame(2, $d['total_pages']);
        self::assertMatchesRegularExpression('/^\d+\.\d{2}$/', $d['items'][0]['effective_price']);
        self::assertLessThanOrEqual((float) $d['items'][1]['effective_price'], (float) $d['items'][0]['effective_price']);
        $r = $c->get('api/catalog/products.php', ['query' => ['q' => 'GHE']]);
        self::assertSame(1, $r['json']['data']['total']);
        $r = $c->get('api/catalog/products.php');
        self::assertSame(20, $r['json']['data']['page_size']);
        $home = $c->get('api/init/home.php');
        self::assertCount(2, $home['json']['data']['featured_products']);
        $blogs = $c->get('api/init/blogs.php');
        self::assertSame(0, $blogs['json']['data']['total']);
    }

    public function testAuthOwnershipCartCheckoutAndIdempotency(): void
    {
        [$tokA, $userA] = $this->appLogin('9876500001');
        [$tokB] = $this->appLogin('9876500002');
        self::assertFalse($userA['profile_complete']);
        $c = $this->client();
        self::assertSame(401, $c->get('api/cart/index.php')['status']);
        self::assertSame('TOKEN_INVALID', $c->get('api/cart/index.php', ['headers' => ['Authorization: Bearer ' . str_repeat('x', 43)]])['json']['error_code']);
        $vt = $c->get('api/auth/verify-token.php', ['headers' => $this->bearer($tokA)]);
        self::assertSame($userA['id'], $vt['json']['data']['user']['id']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $vt['json']['data']['expires_at']);
        $p = $c->request('PATCH', 'api/user/profile.php', ['headers' => $this->bearer($tokA), 'json' => ['name' => 'Asha Patil', 'email' => 'asha@example.test']]);
        self::assertTrue($p['json']['data']['profile_complete']);
        $add = $c->post('api/cart/add.php', ['headers' => $this->bearer($tokA), 'json' => ['product_id' => 1, 'quantity' => 2]]);
        self::assertSame(200, $add['status'], $add['body']);
        self::assertSame('898.00', $add['json']['data']['subtotal']);
        $upd = $c->request('PATCH', 'api/cart/update.php', ['headers' => $this->bearer($tokA), 'json' => ['product_id' => 1, 'quantity' => 3]]);
        self::assertSame(3, $upd['json']['data']['items'][0]['quantity']);
        $addr = $c->post('api/user/addresses.php', ['headers' => $this->bearer($tokA), 'json' => ['name' => 'Asha Patil', 'phone' => '9876500001', 'address_line1' => '7 FC Road', 'city' => 'Pune', 'state' => 'Maharashtra', 'pincode' => '411001']]);
        self::assertSame(201, $addr['status'], $addr['body']);
        $aid = $addr['json']['data']['id'];
        self::assertTrue($addr['json']['data']['is_default']);
        $bad = $c->post('api/user/addresses.php', ['headers' => $this->bearer($tokA), 'json' => ['name' => 'X', 'pincode' => '12']]);
        self::assertSame(422, $bad['status']);
        self::assertArrayHasKey('pincode', $bad['json']['errors']);
        $q = $c->post('api/checkout/quote.php', ['headers' => $this->bearer($tokA), 'json' => ['address_id' => $aid, 'payment_method' => 'upi']]);
        self::assertSame('1347.00', $q['json']['data']['subtotal']);
        // B cannot use A's address
        $foreign = $c->post('api/checkout/quote.php', ['headers' => $this->bearer($tokB), 'json' => ['address_id' => $aid, 'payment_method' => 'upi']]);
        self::assertSame(404, $foreign['status']);
        // Missing Idempotency-Key
        $noKey = $c->post('api/checkout/place-order.php', ['headers' => $this->bearer($tokA), 'json' => ['address_id' => $aid, 'payment_method' => 'upi']]);
        self::assertSame(422, $noKey['status']);
        $h = array_merge($this->bearer($tokA), ['Idempotency-Key: http-order-key-000001']);
        $o1 = $c->post('api/checkout/place-order.php', ['headers' => $h, 'json' => ['address_id' => $aid, 'payment_method' => 'upi']]);
        self::assertSame(201, $o1['status'], $o1['body']);
        $o2 = $c->post('api/checkout/place-order.php', ['headers' => $h, 'json' => ['address_id' => $aid, 'payment_method' => 'upi']]);
        self::assertSame(201, $o2['status']);
        self::assertSame('true', $o2['headers']['idempotent-replayed'] ?? null);
        self::assertSame($o1['json']['data']['id'], $o2['json']['data']['id']);
        $o3 = $c->post('api/checkout/place-order.php', ['headers' => $h, 'json' => ['address_id' => $aid, 'payment_method' => 'cod']]);
        self::assertSame(409, $o3['status']);
        $oid = $o1['json']['data']['id'];
        self::assertSame(1, (int) self::$pdo->query('SELECT COUNT(*) FROM orders WHERE user_id = ' . (int) $userA['id'])->fetchColumn());
        // Ownership
        self::assertSame(404, $c->get('api/user/order.php', ['query' => ['id' => $oid], 'headers' => $this->bearer($tokB)])['status']);
        $list = $c->get('api/user/orders.php', ['headers' => $this->bearer($tokA)]);
        self::assertSame(1, $list['json']['data']['total']);
        // Proof upload: malicious files rejected, valid PNG accepted
        $php = tempnam(sys_get_temp_dir(), 'mfphp');
        file_put_contents($php, '<?php echo "pwned";');
        $svg = tempnam(sys_get_temp_dir(), 'mfsvg');
        file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>');
        foreach ([[$php, 'proof.jpg', 'image/jpeg'], [$svg, 'proof.png', 'image/png'], [self::pngFile(), 'shell.php.png', 'image/png']] as [$f, $name, $mime]) {
            $r = $c->post('api/checkout/payment-proof.php', ['headers' => $this->bearer($tokA), 'multipart' => ['order_id' => (string) $oid, 'file' => new \CURLFile($f, $mime, $name)]]);
            self::assertSame(422, $r['status'], $name . ': ' . $r['body']);
        }
        $r = $c->post('api/checkout/payment-proof.php', ['headers' => $this->bearer($tokB), 'multipart' => ['order_id' => (string) $oid, 'file' => new \CURLFile(self::pngFile(), 'image/png', 'ok.png')]]);
        self::assertSame(404, $r['status']);
        $r = $c->post('api/checkout/payment-proof.php', ['headers' => $this->bearer($tokA), 'json' => ['order_id' => $oid]]);
        self::assertSame(415, $r['status']);
        $r = $c->post('api/checkout/payment-proof.php', ['headers' => $this->bearer($tokA), 'multipart' => ['order_id' => (string) $oid, 'bank_reference' => 'UTR777', 'file' => new \CURLFile(self::pngFile(), 'image/png', 'screenshot.png')]]);
        self::assertSame(200, $r['status'], $r['body']);
        self::assertSame('proof_uploaded', $r['json']['data']['payment_status']);
        $stored = (string) self::$pdo->query("SELECT payment_proof FROM orders WHERE id = $oid")->fetchColumn();
        self::assertMatchesRegularExpression('#^\d{4}/\d{2}/[a-f0-9]{32}\.png$#', $stored);
        self::assertFileExists(self::$env['private'] . '/payment-proofs/' . $stored);
        // Cancel with idempotency
        $ch = array_merge($this->bearer($tokA), ['Idempotency-Key: http-cancel-key-00001']);
        $cx = $c->post('api/checkout/cancel.php', ['headers' => $ch, 'json' => ['order_id' => $oid, 'reason' => 'test']]);
        self::assertSame('cancelled', $cx['json']['data']['order_status']);
        $cx2 = $c->post('api/checkout/cancel.php', ['headers' => $ch, 'json' => ['order_id' => $oid, 'reason' => 'test']]);
        self::assertSame(200, $cx2['status']);
        self::assertSame('true', $cx2['headers']['idempotent-replayed'] ?? null);
        // Wallet recharge (multipart + idempotency)
        $wh = array_merge($this->bearer($tokA), ['Idempotency-Key: http-wallet-key-00001']);
        $w1 = $c->post('api/wallet/requests.php', ['headers' => $wh, 'multipart' => ['amount' => '500', 'file' => new \CURLFile(self::pngFile(), 'image/png', 'pay.png')]]);
        self::assertSame(201, $w1['status'], $w1['body']);
        $w2 = $c->post('api/wallet/requests.php', ['headers' => $wh, 'multipart' => ['amount' => '500', 'file' => new \CURLFile(self::pngFile(), 'image/png', 'pay.png')]]);
        self::assertSame(201, $w2['status']);
        self::assertSame(1, (int) self::$pdo->query('SELECT COUNT(*) FROM wallet_requests WHERE user_id = ' . (int) $userA['id'])->fetchColumn());
        $tx = $c->get('api/wallet/transactions.php', ['headers' => $this->bearer($tokA)]);
        self::assertSame('pending', $tx['json']['data']['recent_requests'][0]['status']);
        // Logout revokes only the current token
        self::assertSame(200, $c->post('api/auth/logout.php', ['headers' => $this->bearer($tokB)])['status']);
        self::assertSame(401, $c->get('api/cart/index.php', ['headers' => $this->bearer($tokB)])['status']);
        self::assertSame(200, $c->get('api/cart/index.php', ['headers' => $this->bearer($tokA)])['status']);
    }

    public function testCookieSessionRequiresCsrfAndConflictsAreRejected(): void
    {
        $web = $this->client();
        $csrf = $web->csrfFrom('login.php');
        $ch = $web->post('api/auth/request-otp.php', ['json' => ['phone' => '9876500010', 'purpose' => 'login']])['json']['data']['challenge_id'];
        $noCsrf = $web->post('api/auth/verify-otp.php', ['json' => ['challenge_id' => $ch, 'phone' => '9876500010', 'otp' => '123456', 'client' => 'web']]);
        self::assertSame(403, $noCsrf['status']);
        self::assertSame('CSRF_INVALID', $noCsrf['json']['error_code']);
        $ok = $web->post('api/auth/verify-otp.php', ['headers' => ['X-CSRF-Token: ' . $csrf], 'json' => ['challenge_id' => $ch, 'phone' => '9876500010', 'otp' => '123456', 'client' => 'web']]);
        self::assertSame(200, $ok['status'], $ok['body']);
        self::assertSame('session', $ok['json']['data']['auth']);
        self::assertArrayNotHasKey('access_token', $ok['json']['data']);
        $newCsrf = $ok['json']['data']['csrf_token'];
        self::assertNotSame($csrf, $newCsrf, 'CSRF token rotates with the session on login');
        self::assertSame(200, $web->get('api/cart/index.php')['status']);
        $m = $web->post('api/cart/add.php', ['json' => ['product_id' => 2, 'quantity' => 1]]);
        self::assertSame(403, $m['status']);
        $m = $web->post('api/cart/add.php', ['headers' => ['X-CSRF-Token: ' . $csrf], 'json' => ['product_id' => 2, 'quantity' => 1]]);
        self::assertSame(403, $m['status'], 'old pre-login token is invalid');
        $m = $web->post('api/cart/add.php', ['headers' => ['X-CSRF-Token: ' . $newCsrf], 'json' => ['product_id' => 2, 'quantity' => 1]]);
        self::assertSame(200, $m['status'], $m['body']);
        // Session of user X + bearer of user Y → AUTH_CONFLICT
        [$tokOther] = $this->appLogin('9876500011');
        $conf = $web->get('api/cart/index.php', ['headers' => $this->bearer($tokOther)]);
        self::assertSame(401, $conf['status']);
        self::assertSame('AUTH_CONFLICT', $conf['json']['error_code']);
        // Authenticated pages render for the session user; customer proof download requires ownership
        $page = $web->get('user/orders.php');
        self::assertSame(200, $page['status']);
        self::assertStringContainsString("script-src 'self'", $page['headers']['content-security-policy'] ?? '');
        self::assertSame(404, $web->get('user/proof.php', ['query' => ['type' => 'order', 'id' => '1']])['status']);
        $anon = $this->client();
        self::assertSame(401, $anon->get('user/proof.php', ['query' => ['type' => 'order', 'id' => '1']])['status']);
        self::assertSame(303, $anon->get('user/profile.php')['status']);
        // Logout (session) needs CSRF
        self::assertSame(403, $web->post('api/auth/logout.php', ['json' => []])['status']);
        self::assertSame(200, $web->post('api/auth/logout.php', ['headers' => ['X-CSRF-Token: ' . $newCsrf], 'json' => []])['status']);
        self::assertSame(401, $web->get('api/cart/index.php')['status']);
    }

    public function testProofDownloadHeadersAndAdminAccess(): void
    {
        $web = $this->client();
        $csrf = $web->csrfFrom('login.php');
        $ch = $web->post('api/auth/request-otp.php', ['json' => ['phone' => '9876500020', 'purpose' => 'login']])['json']['data']['challenge_id'];
        $csrf = $web->post('api/auth/verify-otp.php', ['headers' => ['X-CSRF-Token: ' . $csrf], 'json' => ['challenge_id' => $ch, 'phone' => '9876500020', 'otp' => '123456', 'client' => 'web']])['json']['data']['csrf_token'];
        $h = ['X-CSRF-Token: ' . $csrf];
        $web->post('api/cart/add.php', ['headers' => $h, 'json' => ['product_id' => 1, 'quantity' => 1]]);
        $aid = $web->post('api/user/addresses.php', ['headers' => $h, 'json' => ['name' => 'Ravi Kumar', 'phone' => '9876500020', 'address_line1' => '1 MG Road', 'city' => 'Bengaluru', 'state' => 'Karnataka', 'pincode' => '560001']])['json']['data']['id'];
        $o = $web->post('api/checkout/place-order.php', ['headers' => array_merge($h, ['Idempotency-Key: web-order-key-0000001']), 'json' => ['address_id' => $aid, 'payment_method' => 'bank_transfer']]);
        self::assertSame(201, $o['status'], $o['body']);
        self::assertNotSame('0.00', $o['json']['data']['igst_amount'], 'Maharashtra seller → Karnataka buyer is inter-state');
        self::assertSame('0.00', $o['json']['data']['cgst_amount']);
        $oid = $o['json']['data']['id'];
        $up = $web->post('api/checkout/payment-proof.php', ['headers' => $h, 'multipart' => ['order_id' => (string) $oid, 'file' => new \CURLFile(self::pngFile(), 'image/png', 'bank.png')]]);
        self::assertSame(200, $up['status'], $up['body']);
        $dl = $web->get('user/proof.php', ['query' => ['type' => 'order', 'id' => (string) $oid]]);
        self::assertSame(200, $dl['status']);
        self::assertStringStartsWith('attachment;', $dl['headers']['content-disposition'] ?? '');
        self::assertSame('nosniff', $dl['headers']['x-content-type-options'] ?? null);
        self::assertStringStartsWith("\x89PNG", $dl['body']);
        // Direct URL to the private file is not served
        $path = (string) self::$pdo->query("SELECT payment_proof FROM orders WHERE id = $oid")->fetchColumn();
        self::assertContains($this->client()->get('storage/private/payment-proofs/' . $path)['status'], [403, 404]);
        // Admin: login with throttling, proof download, payment confirmation
        $admin = $this->client();
        self::assertSame(303, $admin->get('admin/proof.php', ['query' => ['type' => 'order', 'id' => (string) $oid]])['status']);
        $form = $admin->get('admin/login.php');
        preg_match('/name="_csrf" value="([a-f0-9]{64})"/', $form['body'], $m);
        $login = $admin->post('admin/login.php', ['raw' => http_build_query(['_csrf' => $m[1], 'email' => 'admin@example.test', 'password' => 'TestAdminPass123']), 'headers' => ['Content-Type: application/x-www-form-urlencoded']]);
        self::assertSame(303, $login['status'], substr($login['body'], 0, 500));
        $adl = $admin->get('admin/proof.php', ['query' => ['type' => 'order', 'id' => (string) $oid]]);
        self::assertSame(200, $adl['status']);
        self::assertStringStartsWith('attachment;', $adl['headers']['content-disposition'] ?? '');
        $page = $admin->get('admin/order.php', ['query' => ['id' => (string) $oid]]);
        preg_match('/name="_csrf" value="([a-f0-9]{64})"/', $page['body'], $m2);
        $noCsrf = $admin->post('admin/order.php?id=' . $oid, ['raw' => http_build_query(['action' => 'confirm_payment']), 'headers' => ['Content-Type: application/x-www-form-urlencoded']]);
        self::assertSame(403, $noCsrf['status']);
        $conf = $admin->post('admin/order.php?id=' . $oid, ['raw' => http_build_query(['_csrf' => $m2[1], 'action' => 'confirm_payment', 'note' => 'ok']), 'headers' => ['Content-Type: application/x-www-form-urlencoded']]);
        self::assertSame(303, $conf['status']);
        self::assertSame('paid', self::$pdo->query("SELECT payment_status FROM orders WHERE id = $oid")->fetchColumn());
        self::assertGreaterThan(0, (int) self::$pdo->query("SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'payment.confirmed' AND resource_id = '$oid'")->fetchColumn());
        $inv = $web->get('user/invoice.php', ['query' => ['id' => (string) $oid]]);
        self::assertSame(200, $inv['status']);
        self::assertStringContainsString('Tax Invoice', $inv['body']);
        self::assertStringContainsString('IGST', $inv['body']);
        // Admin and customer sessions are separate cookies
        self::assertSame(401, $admin->get('api/cart/index.php')['status']);
    }

    public function testAdminLoginThrottle(): void
    {
        $c = $this->client();
        for ($i = 0; $i < 5; $i++) {
            $form = $c->get('admin/login.php');
            preg_match('/name="_csrf" value="([a-f0-9]{64})"/', $form['body'], $m);
            $r = $c->post('admin/login.php', ['raw' => http_build_query(['_csrf' => $m[1], 'email' => 'nobody@example.test', 'password' => 'wrong-' . $i]), 'headers' => ['Content-Type: application/x-www-form-urlencoded']]);
            self::assertSame(401, $r['status']);
        }
        $form = $c->get('admin/login.php');
        preg_match('/name="_csrf" value="([a-f0-9]{64})"/', $form['body'], $m);
        $r = $c->post('admin/login.php', ['raw' => http_build_query(['_csrf' => $m[1], 'email' => 'nobody@example.test', 'password' => 'again']), 'headers' => ['Content-Type: application/x-www-form-urlencoded']]);
        self::assertSame(429, $r['status']);
        $logged = self::$pdo->query("SELECT before_data, after_data FROM admin_audit_logs WHERE action = 'admin.login_failed'")->fetchAll();
        self::assertStringNotContainsString('wrong-', json_encode($logged), 'passwords are never logged');
    }

    public function testMaintenanceModeBlocksCustomersWith503(): void
    {
        [$tok] = $this->appLogin('9876500030');
        $this->setSetting('maintenance_mode', '1');
        try {
            $c = $this->client();
            $r = $c->get('api/cart/index.php', ['headers' => $this->bearer($tok)]);
            self::assertSame(503, $r['status']);
            $this->assertEnvelope($r, false);
            self::assertSame('MAINTENANCE_MODE', $r['json']['error_code']);
            self::assertSame(503, $c->post('api/auth/request-otp.php', ['json' => ['phone' => '9876500031']])['status']);
            $s = $c->get('api/init/settings.php');
            self::assertSame(200, $s['status']);
            self::assertTrue($s['json']['data']['maintenance_mode']);
            $page = $c->get('');
            self::assertSame(503, $page['status']);
            self::assertStringContainsString("back soon", $page['body']);
        } finally {
            $this->setSetting('maintenance_mode', '0');
        }
    }

    public function testLogoutAllRequiresReverification(): void
    {
        [$tok1, $user] = $this->appLogin('9876500040');
        [$tok2] = $this->appLogin('9876500040');
        $c = $this->client();
        $r = $c->post('api/auth/logout-all.php', ['headers' => $this->bearer($tok1), 'json' => []]);
        self::assertSame(422, $r['status']);
        $ch = $c->post('api/auth/request-otp.php', ['json' => ['phone' => $user['phone'], 'purpose' => 'login']])['json']['data']['challenge_id'];
        $r = $c->post('api/auth/logout-all.php', ['headers' => $this->bearer($tok1), 'json' => ['challenge_id' => $ch, 'otp' => '123456']]);
        self::assertSame(200, $r['status'], $r['body']);
        self::assertSame(2, $r['json']['data']['revoked_tokens']);
        self::assertSame(401, $c->get('api/cart/index.php', ['headers' => $this->bearer($tok2)])['status']);
    }

    public function testChangePhoneRevokesOldTokens(): void
    {
        [$tok] = $this->appLogin('9876500050');
        [$tokSecond] = $this->appLogin('9876500050');
        $c = $this->client();
        $ch = $c->post('api/auth/request-otp.php', ['headers' => $this->bearer($tok), 'json' => ['phone' => '9876500051', 'purpose' => 'change_phone']]);
        self::assertSame(200, $ch['status'], $ch['body']);
        $r = $c->post('api/user/change-phone.php', ['headers' => $this->bearer($tok), 'json' => ['challenge_id' => $ch['json']['data']['challenge_id'], 'phone' => '9876500051', 'otp' => '123456']]);
        self::assertSame(200, $r['status'], $r['body']);
        self::assertSame('+919876500051', $r['json']['data']['user']['phone']);
        self::assertSame(401, $c->get('api/cart/index.php', ['headers' => $this->bearer($tok)])['status']);
        self::assertSame(401, $c->get('api/cart/index.php', ['headers' => $this->bearer($tokSecond)])['status']);
        self::assertSame(200, $c->get('api/cart/index.php', ['headers' => $this->bearer($r['json']['data']['access_token'])])['status']);
        // change_phone purpose requires authentication
        self::assertSame(401, $c->post('api/auth/request-otp.php', ['json' => ['phone' => '9876500052', 'purpose' => 'change_phone']])['status']);
    }
}
