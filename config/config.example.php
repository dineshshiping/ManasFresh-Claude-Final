<?php
// ManasFresh private configuration — EXAMPLE ONLY. Contains no real secrets.
//
// The installer writes the real file (mode 0600) to, in order of preference:
//   1. $MANASFRESH_CONFIG_FILE, or $MANASFRESH_PRIVATE_DIR/config.php
//   2. ../manasfresh-private/config.php   (outside the document root — recommended)
//   3. storage/private/config.php         (inside the project; protected by .htaccess, verified by HTTP checks)
// Every value can be overridden by environment variables: MF_DB_HOST, MF_DB_PORT, MF_DB_NAME, MF_DB_USER,
// MF_DB_PASS, MF_BASE_URL, MF_APP_ENV, MF_TRUSTED_PROXIES (comma-separated).
defined('MF_BOOTSTRAPPED') || exit;

return [
    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'manasfresh',
        'user' => 'manasfresh_user',
        'pass' => 'CHANGE_ME',
    ],
    // Canonical URL: scheme + host [+ port] [+ sub-directory], no trailing slash.
    'base_url' => 'https://shop.example.com',
    // production | staging | development
    'app_env' => 'production',
    // Only these proxies may set X-Forwarded-For / X-Forwarded-Proto.
    'trusted_proxies' => [],
];
