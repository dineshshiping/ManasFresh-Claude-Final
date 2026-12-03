# ManasFresh

Organic-products e-commerce platform: PHP 8.1+ backend with a JSON API, server-rendered Bootstrap 5 storefront, admin panel, a six-step web installer, and a Flutter (Provider) Android/iOS app.

## Architecture

```
/                      storefront pages (index.php, products.php, product.php, cart.php, checkout.php, login.php, …)
├── api/               JSON API (one file per route; every route uses includes/Http/Api.php)
├── admin/             admin panel (server-rendered forms, session + CSRF, audit log)
├── user/              signed-in customer pages (profile, addresses, orders, wallet, invoice, proof download)
├── install/           installer (index.php six steps, reset.php destructive reset)
├── includes/
│   ├── Core/          Config, Database (PDO), Settings, Session, Csrf, Auth, Request, Url, Money, Phone, Logger, …
│   ├── Services/      business logic shared by API, pages and admin (Order, Shipping, Gst, Wallet, Otp, Upload, …)
│   ├── Install/       Migrator (schema/seed/migrations, resume), Installer (checks, config, lock), SqlSplitter
│   ├── Http/          Api runner/envelope, Page (storefront), AdminPage, AuthResponder
│   └── views/         PHP templates (store/, admin/, install/, invoice.php)
├── database/          schema.sql (CREATE only) · seed.sql (fresh install only) · reset.sql (destructive) · migrations/
├── assets/            css, js (api-client.js, store.js, admin.js), vendored Bootstrap 5.3.9 + Bootstrap Icons 1.13.2
├── uploads/images/    public product/category/blog/slide images (re-encoded, random names)
├── storage/           logs/, cache/, private/ (fallback private dir — protected by .htaccess)
├── app/               Flutter app
├── bin/               install-cli.php, migrate.php, cleanup.php, generate-app-icons.php
├── tests/             PHPUnit unit / integration / http suites + Apache harness
└── .github/workflows/ci.yml
```

### Request flow

* **Customer data and every customer mutation go through the JSON API.** The browser uses `assets/js/api-client.js` (base URL from config, JSON envelope, cookie session + `X-CSRF-Token`, timeout, retries only for GET or requests carrying an `Idempotency-Key`, 401 handling). The Flutter app uses the same endpoints with a Bearer token.
* **Server-rendered exceptions** (these call the same service classes; none duplicates SQL or business logic):
  * Public SEO pages render initial content directly: `index.php`, `categories.php`, `products.php`, `product.php`, `blogs.php`, `blog.php`, `about.php`, `maintenance.php`.
  * Printable invoice/receipt: `user/invoice.php` and `admin/invoice.php` (`InvoiceService`).
  * Private file downloads: `user/proof.php` (ownership-checked) and `admin/proof.php` (admin, audited).
  * The **admin panel is not API-based**: it is server-rendered forms that call the service layer, with admin session, CSRF on every POST and `admin_audit_logs` entries.
  * The installer.
* Customer pages under `user/` and `cart.php`/`checkout.php` render only a shell; their data comes from the API.

### Key design points

| Area | Implementation |
|---|---|
| Money | Integer paise in PHP (`Money`), `DECIMAL(12,2)` in MySQL, decimal strings in JSON |
| GST | Prices are GST-inclusive. Per line: `gross=unit×qty`, `taxable=ROUND(gross×100/(100+gst),2)`, `tax=gross−taxable`. Same state → CGST/SGST (odd paisa alternated, ≤ ₹0.01 apart); otherwise IGST. Shipping is non-taxable. |
| Shipping | `max(actual, volumetric)` rounded up to the configured increment (default 0.5 kg); smallest active slab ≥ weight, else largest slab + `CEIL(excess)×extra_per_kg`; COD rate + COD handling fee once; `max(…, minimum)`. Unmapped pincodes use the single active fallback zone, prepaid only. |
| Orders | One transaction: lock user → cart → products (ascending id) `FOR UPDATE`, revalidate, snapshot, wallet debit, insert order/items/status logs, decrement stock, remove purchased cart rows, reconcile totals; bounded deadlock retry. |
| Idempotency | `Idempotency-Key` header → SHA-256 stored in `idempotency_keys` in the same transaction. Same key + same body → stored response replayed (`Idempotent-Replayed: true`); different body → 409. Used by place-order, cancel and wallet requests. |
| Wallet | Append-only ledger (DB triggers block UPDATE/DELETE). Every change locks the user row, checks a unique operation key and writes before/after balances. Admin has a reconciliation report. |
| Auth | OTP challenges with slow-hashed, HMAC-peppered codes, row-locked attempt counting, single use; rate limits per phone and per trusted IP; Firebase ID tokens verified server-side (`firebase/php-jwt` 7.2.2). Bearer tokens: 32 random bytes, only SHA-256 stored. |
| Time | DB session `time_zone='+00:00'`; API timestamps are `YYYY-MM-DDTHH:MM:SSZ`; store timezone only for display and invoices. |
| Security | Prepared statements, allowlisted identifiers, context escaping, HTML sanitizer for rich content, CSP/frame/nosniff/referrer/HSTS headers, separate `MFSESS`/`MFADMIN`/`MFINSTALL` cookies (HttpOnly, SameSite, Secure on HTTPS, base-path scoped), session regeneration on login, image re-encoding, private payment proofs. |

### Order and payment states

| Method | On placement | Later |
|---|---|---|
| Wallet | `paid` / `confirmed` (atomic debit) | — |
| COD | `pending` / `confirmed` | `paid` when marked delivered |
| UPI / bank transfer | `pending` / `pending` | proof upload → `proof_uploaded`; admin confirm → `paid`/`confirmed`; admin reject → `failed` (customer may upload again until the order is terminal) |

Order transitions: `pending→confirmed|cancelled`, `confirmed→processing|cancelled`, `processing→shipped|cancelled` (admin only), `shipped→delivered`. Invalid or stale transitions return 409. Customers can cancel `pending`/`confirmed` orders. Cancelling restores stock once (`stock_restored`) and refunds paid non-COD orders to the wallet once (unique operation key). Orders and financial rows are never deleted.

A document number is generated when an order is confirmed: **Tax Invoice** (`MF/INV/…`) when a valid seller GSTIN is configured, otherwise **Order Receipt** (`MF/RCPT/…`). Discounts are out of scope: `discount_amount` is always `0.00` and client discount/total fields are rejected with 422.

## API

Envelope for every response (HTTP 204 is never used):

```json
{"success": true, "message": "OK", "data": {}, "error_code": null}
```

Failures set `success=false`, `data=null` and a stable `error_code`. Validation failures (422) also include an `errors` object with field messages. Status codes: 400 invalid JSON, 401 unauthenticated, 403 forbidden/CSRF, 404 not found or not owned, 405, 409 duplicate/stale/key reuse, 413, 415 wrong content type, 422 validation, 429 rate limit, 503 maintenance (`MAINTENANCE_MODE`). Lists return `items, page, page_size, total, total_pages` (default 20, max 100). Unknown query parameters and sort keys are rejected.

| Method | Path | Auth |
|---|---|---|
| POST | `api/auth/request-otp.php` `{phone,purpose}` | public, rate-limited (`change_phone` requires auth) |
| POST | `api/auth/verify-otp.php` `{challenge_id,phone,otp,client?,device_name?}` | public; `client=web` needs CSRF and returns a session, `app` returns a token |
| POST | `api/auth/firebase-exchange.php` `{id_token,client?,device_name?}` | public |
| GET | `api/auth/verify-token.php` | Bearer only |
| POST | `api/auth/logout.php` | session+CSRF or Bearer |
| POST | `api/auth/logout-all.php` `{challenge_id,otp}` or `{firebase_id_token}` | auth + OTP re-verification |
| GET | `api/init/settings.php` · `home.php` · `about.php` · `blogs.php` · `blog.php?id=` | public (`settings` works during maintenance) |
| GET | `api/catalog/categories.php` · `products.php` · `product.php?id=` | public |
| GET · POST · PATCH · DELETE | `api/cart/index.php` · `add.php` · `update.php` · `remove.php?product_id=` | auth |
| POST | `api/checkout/quote.php` `{address_id,payment_method?}` | auth |
| POST | `api/checkout/place-order.php` `{address_id,payment_method,notes?}` | auth + Idempotency-Key |
| POST | `api/checkout/payment-proof.php` multipart `order_id,file,bank_reference?` | auth |
| POST | `api/checkout/cancel.php` `{order_id,reason?}` | auth + Idempotency-Key |
| GET/PATCH | `api/user/profile.php` | auth |
| POST | `api/user/change-phone.php` | auth + OTP; all old tokens revoked, a new credential returned |
| GET/POST/PATCH/DELETE | `api/user/addresses.php[?id=]` | auth |
| GET | `api/user/orders.php` · `order.php?id=` | auth (owned only) |
| GET | `api/wallet/transactions.php` | auth |
| POST | `api/wallet/requests.php` multipart `amount,file,reference_note?` | auth + Idempotency-Key |

"auth" means a cookie session (CSRF required on mutations) **or** a Bearer token. A session and a token for different users → 401 `AUTH_CONFLICT`. Product search covers name, SKU and short description; sorts are `newest, price_asc, price_desc, name_asc, popular`, each with an id tie-breaker.

`api/init/settings.php` returns only `Settings::PUBLIC_ALLOWLIST` (store name, contact, currency, enabled flags, OTP mode/limits, Firebase *web client* identifiers). Secrets, bank account details, UPI ID, SMTP and password-type settings are never returned there; UPI/bank instructions appear only in a signed-in customer's own unpaid order and wallet responses.

## Requirements

* PHP 8.1+ with `pdo_mysql, json, mbstring, openssl, fileinfo, curl, gd` (GD with JPEG, PNG, WebP)
* MySQL 5.7+ or MariaDB 10.3+ (InnoDB, utf8mb4); the DB user needs CREATE, ALTER, INDEX, REFERENCES, TRIGGER
* Apache 2.4 with `AllowOverride All` (mod_rewrite, mod_headers, mod_authz_core), `upload_max_filesize ≥ 6M`, `post_max_size ≥ 8M`
* Composer 2 (or upload a `vendor/` built elsewhere) — needed for Firebase verification; PHPUnit is dev-only

## Setup

See [QUICKSTART.md](QUICKSTART.md). In short: upload files, set `MANASFRESH_SETUP_TOKEN`, run `composer install --no-dev`, open `/install/`, follow the six steps.

### Private files

The installer stores `config.php` (mode 0600), `install.lock`, the optional `setup-token.txt` and payment proofs in a private directory, chosen in this order:

1. `MANASFRESH_PRIVATE_DIR` (and optionally `MANASFRESH_CONFIG_FILE`)
2. `../manasfresh-private/` next to the project, i.e. outside the document root (created automatically when the parent is writable)
3. `storage/private/` inside the project — protected by deny-all `.htaccess`. The installer's step 6 requests these files over HTTP and refuses to finish if any is downloadable.

### Upgrades

`php bin/migrate.php` (or Admin → Maintenance → enable installer in upgrade mode). Only unapplied files in `database/migrations/` run; checksums and status are tracked in `schema_migrations`. Upgrades never run `seed.sql` or `reset.sql`, never overwrite settings (new settings use `INSERT IGNORE`) and refuse `DROP/TRUNCATE/DELETE` statements.

MySQL DDL commits implicitly, so schema creation and migrations are **not atomic**. Each statement is verified against `information_schema`; on failure the step is recorded as `failed` with the statement number. Fix the cause and re-run: objects that already exist are skipped. If you prefer a clean start, restore your backup or use the reset.

### Database reset — deletes all data

`install/reset.php` runs `database/reset.sql`, which **drops all 21 tables**. It is only reachable after an admin enables the installer in reset mode (Admin → Maintenance, password re-entry, 30-minute window), and then requires a new setup token, admin email + password, the typed database name, dedicated-database and backup acknowledgements, and a second confirmation. `FOREIGN_KEY_CHECKS=1` is restored in a `finally` block on the same connection. Back up first (`mysqldump --single-transaction`) together with the private directory and `uploads/`.

### Scheduled cleanup

`php bin/cleanup.php` daily (cron). Defaults (Admin → Settings → Retention): expired OTP challenges 30 days, revoked/expired tokens 90 days, expired idempotency keys, abandoned temp uploads 24 h, payment-proof **files** 180 days after the order/request is terminal, admin audit logs ≥ 365 days. Orders, items, ledgers and status logs are never deleted. Accounts with history are deactivated and anonymized from the admin user page instead of deleted.

## Mobile app

| Item | Value |
|---|---|
| Flutter / Dart | 3.50.1 stable / 3.14.0 (`environment.sdk: ^3.14.0`, `pubspec.lock` committed, exact package versions in `pubspec.yaml`) |
| Android | applicationId `com.manasfresh.app`, minSdk 24, target/compile SDK 36, AGP 9.3.1, Kotlin 2.4.20, Gradle 9.5.0 wrapper, JDK 17 |
| iOS | bundle ID `com.manasfresh.app`, deployment target 15.0, Xcode 26+ (Firebase iOS SDK 13 needs Swift tools 6.2) |

Configuration comes only from `--dart-define`: `API_BASE_URL`, `APP_ENV` (`development|staging|production`) and, for Firebase phone auth, `FIREBASE_API_KEY`, `FIREBASE_APP_ID`, `FIREBASE_PROJECT_ID`, `FIREBASE_SENDER_ID`. Staging, production and every release build require `https`; `http` is accepted only in debug builds pointing at `localhost`/`127.0.0.1`/`10.0.2.2`, and Android allows cleartext only through the debug-only network security config. The token is kept in `flutter_secure_storage`, removed on logout or 401, and never logged. Release signing reads an uncommitted `android/key.properties`. Details: [app/README.md](app/README.md), [FIREBASE.md](FIREBASE.md).

## Tests and CI

```bash
composer install
vendor/bin/phpunit --testsuite unit
MF_TEST_DB_HOST=127.0.0.1 MF_TEST_DB_USER=root MF_TEST_DB_PASS=… vendor/bin/phpunit --testsuite integration
HTTPD_BIN=… HTTPD_MODULES=… PHP_FPM_BIN=… tests/tools/run-http-tests.sh   # Apache + PHP-FPM, real .htaccess
bash tests/tools/security-scan.sh
cd app && dart format --output=none --set-exit-if-changed lib test && flutter analyze && flutter test && flutter build apk --debug --dart-define=API_BASE_URL=http://10.0.2.2:8080
```

`.github/workflows/ci.yml` runs every backend check (PHP lint, security scan, unit, integration and HTTP suites) under nine conditions:

| PHP | Database | Condition |
|---|---|---|
| 8.1 | MySQL 5.7 | defaults |
| 8.1 | MariaDB 10.3 | defaults |
| 8.2 | MySQL 8.0 | server time zone −08:00 |
| 8.2 | MariaDB 10.6 | restricted DB user (only `mf_test_%`, no SUPER) |
| 8.3 | MariaDB 10.11 | empty `sql_mode`, PHP `date.timezone=Asia/Kolkata`, OPcache with `validate_timestamps=0` |
| 8.3 | MySQL 8.4 | restricted user + binary logging (shared host) |
| 8.4 | MySQL 8.4 | server time zone +05:30, empty `sql_mode`, PHP time zone America/New_York |
| 8.4 | MariaDB 11.4 | `ONLY_FULL_GROUP_BY` + strict, binary logging, restricted user, OPcache with `validate_timestamps=0` |
| 8.4 | MySQL 5.7 | server time zone +09:00, PHP time zone Asia/Tokyo |

A separate job installs on MySQL 8.4 with binary logging and a user without SUPER and **without** `log_bin_trust_function_creators`. It expects the installer to stop at the trigger step with an actionable message, then resume cleanly once the setting is fixed. Each HTTP run covers both the document-root and the nested sub-directory deployment.

Mobile: Flutter format/analyze/test plus a debug APK (development, http emulator host), a release APK (production, https, checked to contain no cleartext/debug network config) and a staging App Bundle, each uploaded as an artifact, and an iOS `--no-codesign` release build on `macos-26`.

Manual acceptance steps: [TESTING_CHECKLIST.md](TESTING_CHECKLIST.md).

## Known limits of this version

* No discounts/coupons, no email sending (SMTP settings are stored only), no online payment gateway (UPI/bank are manual with proof review).
* The SMS provider is a generic HTTPS webhook (`POST {to,message,sender_id}` with a Bearer token); a specific gateway may need a small adapter.
* Phone change with Firebase OTP is implemented on the web; in the app it is available for server-side OTP modes.
