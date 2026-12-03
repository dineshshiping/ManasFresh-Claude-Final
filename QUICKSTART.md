# Quick start

## A. Shared hosting (cPanel-style, Apache)

1. **Create an empty database** (utf8mb4) and a user with ALL privileges on it (TRIGGER is required).
2. **Upload the project** into the web root (`public_html/`) or a sub-directory (`public_html/shop/`). Keep `.htaccess` files.
3. **Dependencies:** run `composer install --no-dev --optimize-autoloader` on the server, or run it locally and upload the `vendor/` folder. Without `vendor/`, Firebase OTP is unavailable (other modes work).
4. **Setup token:** generate one (`openssl rand -hex 24`) and either
   * set the environment variable `MANASFRESH_SETUP_TOKEN` (hosting panel, or `SetEnv` in the vhost), or
   * create `manasfresh-private/setup-token.txt` **one level above** the project folder (outside the web root).
   File tokens are ignored when the private directory is inside the web root.
5. Open `https://your-domain/install/` (or `/shop/install/`) and enter the token.
6. Follow the steps:
   1. **Requirements** — fix any ✖ rows (PHP extensions, upload limits, writable folders).
   2. **Database** — host (often `localhost`), port, name, user, password, **canonical base URL** (confirm the suggestion; scheme + host + optional port + sub-directory), environment, optional trusted proxies.
   3. **Schema** — creates 21 tables + 2 triggers, seeds defaults once, applies migrations. If it stops, fix the reported problem and press *Resume*.
   4. **Administrator** — name, email, E.164 mobile, password (≥ 12 chars, letters + digits).
   5. **Store settings** — timezone, seller legal name/state/GSTIN, OTP provider, payment methods (each enabled only when its details validate), starter shipping rates and pincodes (COD needs at least one COD pincode). Dummy OTP is rejected for production.
   6. **Verify & finish** — checks config, tables, triggers, migrations, admin, app secret, OTP, payments, fallback zone, and requests protected files over HTTP. Finishing writes `install.lock`; the installer then returns 404.
7. Sign in at `/admin/login.php`, add categories, products (price **including** GST, weight/dimensions, HSN), pincodes and slides.
8. Add a daily cron job: `php /path/to/project/bin/cleanup.php`.

## B. Local development

```bash
composer install
mysql -uroot -e "CREATE DATABASE manasfresh CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
export MANASFRESH_PRIVATE_DIR=$PWD/../manasfresh-private MANASFRESH_SETUP_TOKEN=$(openssl rand -hex 24)
export MF_DB_HOST=127.0.0.1 MF_DB_NAME=manasfresh MF_DB_USER=root MF_DB_PASS= MF_ADMIN_PASSWORD='ChooseAStrongOne123' MF_DUMMY_OTP=246810
php bin/install-cli.php --base-url=http://127.0.0.1:8080 --env=development \
  --admin-name="Dev Admin" --admin-email=dev@example.test --admin-phone=+919000000001 \
  --seller-name="ManasFresh Dev" --seller-state=Maharashtra --timezone=Asia/Kolkata \
  --otp-mode=dummy --upi-id=shop@okbank --cod --starter-pincodes="411001,1,1,Pune,Maharashtra" --skip-http-probes
php -S 127.0.0.1:8080
```

`php -S` does not read `.htaccess`, so use it only for development. Use Apache to test the deny rules (`tests/tools/apache-harness.sh start`). Secrets for the CLI installer come from environment variables, never from command-line arguments.

## C. Flutter app

```bash
cd app
flutter pub get --enforce-lockfile
# Android emulator against the local server (debug builds only may use http)
flutter run --dart-define=API_BASE_URL=http://10.0.2.2:8080 --dart-define=APP_ENV=development
# Release
flutter build apk --release --dart-define=API_BASE_URL=https://your-domain --dart-define=APP_ENV=production
flutter build ios --release --dart-define=API_BASE_URL=https://your-domain --dart-define=APP_ENV=production
```

For Firebase OTP add the four `FIREBASE_*` defines (see [FIREBASE.md](FIREBASE.md)). For release signing create `app/android/key.properties` (not committed):

```
storeFile=/secure/path/upload-keystore.jks
storePassword=…
keyAlias=upload
keyPassword=…
```

## D. Upgrading

1. Back up the database, the private directory and `uploads/`.
2. Upload the new code (do not overwrite the private directory).
3. Run `php bin/migrate.php`, or Admin → Maintenance → *Enable installer* (upgrade mode) and apply migrations at `/install/`.
