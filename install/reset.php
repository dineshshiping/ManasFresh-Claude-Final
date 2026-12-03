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
use ManasFresh\Services\AuditLogger;

/*
 * DESTRUCTIVE database reset (database/reset.sql drops all 21 application tables).
 * Requirements, all enforced server-side:
 *   1. installed + admin enabled the installer in "reset" mode (time-limited server-side flag)
 *   2. a valid, unused one-time setup token (installer session)
 *   3. admin re-authentication (email + password of an active admin)
 *   4. CSRF token, typed database name, dedicated-database and backup acknowledgements
 *   5. a second confirmation step with a single-use nonce
 */
$flag = Installer::enableFlag();
if (!Config::isInstalled() || ($flag['mode'] ?? '') !== 'reset') {
    http_response_code(404);
    exit('Not found');
}
SecurityHeaders::send();
header('Cache-Control: no-store');
Session::start(Session::INSTALLER, 'install');
if (empty($_SESSION['installer_ok'])) {
    header('Location: index.php', true, 303);
    exit;
}
$pdo = Database::connect(Config::get('db'));
Database::setPdo($pdo);
$m = new Migrator($pdo, MF_ROOT . '/database');
$dbName = $m->databaseName();
$tables = array_values(array_intersect(Migrator::REQUIRED_TABLES, $m->existingTables()));
$errors = [];
$stage = 'form';
$dropped = [];

if (Request::method() === 'POST') {
    try {
        Csrf::require();
        if (($_POST['stage'] ?? '') === 'confirm') {
            $nonce = (string) ($_POST['nonce'] ?? '');
            $pending = $_SESSION['reset_pending'] ?? null;
            unset($_SESSION['reset_pending']);
            if (!is_array($pending) || $pending['expires'] < time() || !hash_equals((string) $pending['nonce'], $nonce)) {
                throw new MigrationException('The confirmation expired. Start again.');
            }
            Logger::critical('database_reset_started', ['admin_id' => $pending['admin_id'], 'database' => $dbName, 'ip' => Request::clientIp()]);
            AuditLogger::log(['id' => $pending['admin_id'], 'name' => $pending['admin_name']], 'installer.reset_executed', 'database', $dbName);
            $dropped = $m->reset();
            @unlink(Config::installLockFile());
            Installer::disable();
            Logger::critical('database_reset_completed', ['admin_id' => $pending['admin_id'], 'dropped' => $dropped]);
            $stage = 'done';
        } else {
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $st = $pdo->prepare("SELECT * FROM users WHERE email = ? AND is_admin = 1 AND status = 'active'");
            $st->execute([$email]);
            $admin = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($admin === null || !password_verify((string) ($_POST['password'] ?? ''), (string) $admin['password'])) {
                AuditLogger::log(null, 'installer.reset_reauth_failed', 'database', $dbName);
                $errors['password'] = 'Administrator re-authentication failed.';
            }
            if (!hash_equals($dbName, (string) ($_POST['typed_db'] ?? ''))) {
                $errors['typed_db'] = 'Type the exact database name.';
            }
            if (empty($_POST['ack_dedicated'])) {
                $errors['ack_dedicated'] = 'Confirm that this database is dedicated to ManasFresh.';
            }
            if (empty($_POST['ack_backup'])) {
                $errors['ack_backup'] = 'Confirm that you have a verified backup.';
            }
            if ($errors === []) {
                AuditLogger::log($admin, 'installer.reset_requested', 'database', $dbName);
                $_SESSION['reset_pending'] = ['nonce' => bin2hex(random_bytes(16)), 'admin_id' => (int) $admin['id'], 'admin_name' => $admin['name'], 'expires' => time() + 300];
                $stage = 'confirm';
            }
        }
    } catch (MigrationException | \ManasFresh\Core\ApiException $ex) {
        $errors['_'] = $ex->getMessage();
    }
}
$e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>Reset database · ManasFresh</title><link rel="stylesheet" href="../assets/vendor/bootstrap/css/bootstrap.min.css"><link rel="stylesheet" href="../assets/css/admin.css"></head>
<body class="admin"><main class="container py-4" id="main">
<h1 class="h3 text-danger">Reset database — deletes ALL data</h1>
<?php if (isset($errors['_'])): ?><div class="alert alert-danger"><?= $e($errors['_']) ?></div><?php endif; ?>
<?php if ($stage === 'done'): ?>
  <div class="alert alert-success">Dropped <?= count($dropped) ?> table(s). The install lock was removed. <a href="index.php">Run a fresh installation</a> (a new setup token is required).</div>
<?php elseif ($stage === 'confirm'): ?>
  <div class="card card-body border-danger">
    <p class="fw-bold">Last chance. This will permanently drop these tables in <code><?= $e($dbName) ?></code>:</p>
    <p class="mono small"><?= $e(implode(', ', $tables)) ?></p>
    <p>All orders, customers, wallets, invoices and settings will be lost. Uploaded files are not deleted.</p>
    <form method="post"><?= Csrf::field() ?><input type="hidden" name="stage" value="confirm"><input type="hidden" name="nonce" value="<?= $e($_SESSION['reset_pending']['nonce']) ?>">
      <button class="btn btn-danger">Yes, drop all tables now</button> <a class="btn btn-outline-secondary" href="index.php">Cancel</a></form>
  </div>
<?php else: ?>
  <div class="alert alert-warning"><strong>Back up first.</strong> Export the database (e.g. <code>mysqldump --single-transaction <?= $e($dbName) ?> &gt; backup.sql</code>) and copy the private directory and uploads. Reset cannot be undone. <code>SET FOREIGN_KEY_CHECKS=1</code> is restored on the same connection even if a statement fails.</div>
  <p class="small">Tables that will be dropped (<?= count($tables) ?>): <span class="mono"><?= $e(implode(', ', $tables)) ?></span></p>
  <form method="post" class="card card-body" novalidate><?= Csrf::field() ?><input type="hidden" name="stage" value="form">
    <div class="row g-3">
      <div class="col-md-6"><label class="form-label" for="em">Admin email</label><input class="form-control" id="em" name="email" type="email" autocomplete="username"></div>
      <div class="col-md-6"><label class="form-label" for="pw">Admin password</label><input class="form-control" id="pw" name="password" type="password" autocomplete="current-password"><?php if (isset($errors['password'])): ?><div class="invalid-feedback d-block"><?= $e($errors['password']) ?></div><?php endif; ?></div>
      <div class="col-md-6"><label class="form-label" for="db">Type the database name <code><?= $e($dbName) ?></code></label><input class="form-control" id="db" name="typed_db" autocomplete="off"><?php if (isset($errors['typed_db'])): ?><div class="invalid-feedback d-block"><?= $e($errors['typed_db']) ?></div><?php endif; ?></div>
      <div class="col-12 form-check ms-2"><input class="form-check-input" type="checkbox" id="ad" name="ack_dedicated" value="1"><label class="form-check-label" for="ad">This database is dedicated to ManasFresh (no other application's tables).</label><?php if (isset($errors['ack_dedicated'])): ?><div class="invalid-feedback d-block"><?= $e($errors['ack_dedicated']) ?></div><?php endif; ?></div>
      <div class="col-12 form-check ms-2"><input class="form-check-input" type="checkbox" id="ab" name="ack_backup" value="1"><label class="form-check-label" for="ab">I have a verified backup and understand all data will be deleted.</label><?php if (isset($errors['ack_backup'])): ?><div class="invalid-feedback d-block"><?= $e($errors['ack_backup']) ?></div><?php endif; ?></div>
    </div>
    <button class="btn btn-outline-danger mt-3">Continue to final confirmation</button>
  </form>
<?php endif; ?>
</main></body></html>
