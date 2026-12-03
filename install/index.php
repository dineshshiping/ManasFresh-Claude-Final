<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Config;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Logger;
use ManasFresh\Core\Request;
use ManasFresh\Core\SecurityHeaders;
use ManasFresh\Core\Session;
use ManasFresh\Install\Installer;
use ManasFresh\Install\MigrationException;
use ManasFresh\Install\Migrator;
use ManasFresh\Services\GstCalculator;

// Loopback probe used by the HTTP checks: reports only whether an Authorization header reached PHP.
if (($_GET['probe'] ?? '') === 'auth') {
    if (!Installer::isAccessible()) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['authorization' => Request::authorization() !== null]);
    exit;
}

if (!Installer::isAccessible()) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Not found');
}
SecurityHeaders::send();
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
Session::start(Session::INSTALLER, 'install');

$installed = Config::isInstalled();
$errors = [];
$messages = [];
$view = 'token';

/** @return PDO */
$pdo = static function (): PDO {
    $p = Database::connect(Config::get('db'));
    Database::setPdo($p);
    return $p;
};
$suggestBaseUrl = static function (): string {
    // Request headers are only a suggestion; the operator confirms the canonical URL.
    $scheme = Request::isSecure() ? 'https' : 'http';
    $host = preg_replace('/[^A-Za-z0-9.:\-\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $path = rtrim(dirname(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/install/index.php'))), '/');
    return $scheme . '://' . $host . ($path === '/' || $path === '\\' ? '' : $path);
};

try {
    // ---- Token gate (one-time setup token, constant-time comparison) ----
    if (empty($_SESSION['installer_ok'])) {
        if (Request::method() === 'POST' && isset($_POST['setup_token'])) {
            Csrf::require();
            if (Installer::verifySetupToken((string) $_POST['setup_token'])) {
                Session::regenerate();
                $_SESSION['installer_ok'] = true;
                $_SESSION['setup_token_sha'] = hash('sha256', (string) $_POST['setup_token']);
                header('Location: index.php', true, 303);
                exit;
            }
            usleep(500000);
            Logger::warning('installer_token_rejected', ['ip' => Request::clientIp()]);
            $errors['setup_token'] = 'The setup token is not valid (or it was already used to complete an installation).';
        }
        $view = 'token';
    } elseif ($installed) {
        // ---- Post-install: only upgrade (or reset via reset.php) when an admin enabled the installer ----
        $flag = Installer::enableFlag();
        $view = 'installed';
        $m = new Migrator($pdo(), MF_ROOT . '/database');
        if (Request::method() === 'POST' && ($_POST['action'] ?? '') === 'upgrade') {
            Csrf::require();
            if (($flag['mode'] ?? '') !== 'upgrade') {
                throw new MigrationException('The installer was not enabled in upgrade mode.');
            }
            $messages = $m->upgrade();
            $messages[] = 'Upgrade finished.';
            Logger::info('installer_upgrade', ['log' => $messages]);
        }
        $pending = $m->pendingMigrations();
    } else {
        $step = (int) ($_GET['step'] ?? ($_SESSION['step'] ?? 1));
        $step = max(1, min(6, $step));
        // Prerequisites derived from real state, not only from the session.
        $hasConfig = Config::hasDatabase() && is_file(Config::configFile());
        if ($step >= 3 && !$hasConfig) {
            $step = 2;
        }
        $view = 'step' . $step;
        $isPost = Request::method() === 'POST';
        if ($isPost) {
            Csrf::require();
        }
        switch ($step) {
            case 1:
                $checks = Installer::requirements();
                $blocking = array_filter($checks, static fn ($c) => !$c['ok'] && $c['level'] === 'error');
                if ($isPost && !$blocking) {
                    $_SESSION['step'] = 2;
                    header('Location: index.php?step=2', true, 303);
                    exit;
                }
                break;
            case 2:
                if ($isPost) {
                    $db = ['host' => trim((string) ($_POST['db_host'] ?? '')), 'port' => (int) ($_POST['db_port'] ?? 3306), 'name' => trim((string) ($_POST['db_name'] ?? '')),
                        'user' => trim((string) ($_POST['db_user'] ?? '')), 'pass' => (string) ($_POST['db_pass'] ?? '')];
                    $env = in_array($_POST['app_env'] ?? '', Config::ENVIRONMENTS, true) ? $_POST['app_env'] : 'production';
                    try {
                        $baseUrl = Config::validateBaseUrl((string) ($_POST['base_url'] ?? ''), $env !== 'development');
                    } catch (\InvalidArgumentException $e) {
                        $errors['base_url'] = $e->getMessage();
                    }
                    if ($db['host'] === '' || $db['user'] === '') {
                        $errors['db_host'] = 'Host and username are required.';
                    }
                    if ($errors === []) {
                        Installer::testConnection($db);
                        $proxies = array_values(array_filter(array_map('trim', explode(',', (string) ($_POST['trusted_proxies'] ?? ''))), static fn ($p) => $p !== '' && (filter_var(explode('/', $p)[0], FILTER_VALIDATE_IP) !== false)));
                        Installer::writeConfig($db, $baseUrl, $env, $proxies);
                        $_SESSION['step'] = 3;
                        header('Location: index.php?step=3', true, 303);
                        exit;
                    }
                }
                break;
            case 3:
                $m = new Migrator($pdo(), MF_ROOT . '/database');
                $state = $m->inspect();
                if ($isPost) {
                    $messages = $m->install();
                    $state = $m->inspect();
                    if ($state['state'] === 'installed') {
                        $_SESSION['step'] = 4;
                        $_SESSION['schema_log'] = $messages;
                        header('Location: index.php?step=4', true, 303);
                        exit;
                    }
                }
                break;
            case 4:
                $p = $pdo();
                if ((new Migrator($p, MF_ROOT . '/database'))->inspect()['state'] !== 'installed') {
                    header('Location: index.php?step=3', true, 303);
                    exit;
                }
                $adminExists = Installer::adminExists($p);
                if ($isPost) {
                    if (!$adminExists) {
                        $errors = Installer::createAdmin($p, $_POST);
                    }
                    if ($errors === []) {
                        $_SESSION['step'] = 5;
                        header('Location: index.php?step=5', true, 303);
                        exit;
                    }
                }
                break;
            case 5:
                $p = $pdo();
                if (!Installer::adminExists($p)) {
                    header('Location: index.php?step=4', true, 303);
                    exit;
                }
                $current = $p->query('SELECT setting_key, setting_value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
                $rates = $p->query('SELECT r.*, z.zone_name FROM shipping_rates r JOIN shipping_zones z ON z.id = r.zone_id ORDER BY r.zone_id, r.slab_kg')->fetchAll(PDO::FETCH_ASSOC);
                if ($isPost) {
                    $errors = Installer::saveStoreSettings($p, $_POST);
                    if ($errors === []) {
                        $_SESSION['step'] = 6;
                        header('Location: index.php?step=6', true, 303);
                        exit;
                    }
                }
                break;
            case 6:
                $p = $pdo();
                $checks = Installer::verify($p, true);
                $allOk = !array_filter($checks, static fn ($c) => !$c['ok']);
                if ($isPost && $allOk) {
                    $done = Installer::finalize($p, (string) ($_SESSION['setup_token_sha'] ?? ''), true);
                    Logger::info('installer_completed', ['by_this_request' => $done]);
                    Session::destroy();
                    $view = 'done';
                    $completedHere = $done;
                }
                break;
        }
    }
} catch (MigrationException $e) {
    $errors['_'] = $e->getMessage();
} catch (\PDOException $e) {
    Logger::error('installer_db_error', ['code' => $e->errorInfo[1] ?? $e->getCode()]);
    $errors['_'] = 'Database error (code ' . (int) ($e->errorInfo[1] ?? 0) . '). Check the database user privileges (CREATE, ALTER, INDEX, TRIGGER, REFERENCES) and try again.';
} catch (\ManasFresh\Core\ApiException $e) {
    $errors['_'] = $e->getMessage();
}

$e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$err = static fn (string $f) => isset($errors[$f]) ? '<div class="invalid-feedback d-block">' . $e($errors[$f]) . '</div>' : '';
$val = static fn (string $f, string $d = '') => $e(is_string($_POST[$f] ?? null) && $f !== 'db_pass' && !str_contains($f, 'password') && !str_contains($f, 'token') ? $_POST[$f] : $d);
require MF_ROOT . '/includes/views/install/page.php';
