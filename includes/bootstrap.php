<?php

declare(strict_types=1);

/**
 * Shared bootstrap for every entry point (pages, API, admin, installer, CLI).
 * Loads the autoloader, configuration, error handling and UTC defaults.
 */

if (defined('MF_BOOTSTRAPPED')) {
    return;
}
define('MF_BOOTSTRAPPED', true);
define('MF_ROOT', dirname(__DIR__));
define('MF_VERSION', '1.0.0');

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    echo 'ManasFresh requires PHP 8.1 or newer.';
    exit(1);
}

// PHP runtime always works in UTC; the store timezone is used only for display.
date_default_timezone_set('UTC');
ini_set('default_charset', 'UTF-8');
if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'ManasFresh\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = __DIR__ . '/' . $relative . '.php';
    if (is_file($file)) {
        require $file;
    }
});

$composerAutoload = MF_ROOT . '/vendor/autoload.php';
if (is_file($composerAutoload)) {
    require $composerAutoload;
}

require __DIR__ . '/helpers.php';

ManasFresh\Core\ErrorHandler::register();
