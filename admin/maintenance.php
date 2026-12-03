<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Config;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;
use ManasFresh\Http\AdminPage;
use ManasFresh\Install\Installer;
use ManasFresh\Install\Migrator;
use ManasFresh\Services\AdminAuth;
use ManasFresh\Services\AuditLogger;
use ManasFresh\Services\CleanupService;

$admin = AdminPage::start();
if (AdminPage::isPost()) {
    $action = (string) AdminPage::post('action');
    AdminPage::handle(static function () use ($action, $admin): void {
        switch ($action) {
            case 'maintenance':
                $on = AdminPage::post('maintenance_mode') === '1' ? '1' : '0';
                $before = Settings::get('maintenance_mode');
                Settings::set('maintenance_mode', $on);
                AuditLogger::log($admin, 'settings.maintenance_mode', 'settings', 'maintenance_mode', ['value' => $before], ['value' => $on]);
                break;
            case 'enable_installer':
                AdminAuth::reauthenticate($admin, (string) ($_POST['password'] ?? ''));
                $mode = AdminPage::post('mode') === 'reset' ? 'reset' : 'upgrade';
                Installer::enable((int) $admin['id'], $mode, 30);
                AuditLogger::log($admin, $mode === 'reset' ? 'installer.reset_enabled' : 'installer.upgrade_enabled', 'installer', $mode, null, ['expires_in_minutes' => 30]);
                break;
            case 'disable_installer':
                Installer::disable();
                AuditLogger::log($admin, 'installer.disabled', 'installer', null);
                break;
            case 'cleanup':
                $r = CleanupService::run();
                AuditLogger::log($admin, 'maintenance.cleanup', 'system', null, null, $r);
                break;
            default:
                throw ApiException::validation([], 'Unknown action.');
        }
    }, 'Done.', 'admin/maintenance.php');
}
$m = new Migrator(Database::pdo(), MF_ROOT . '/database');
$migrations = $m->migrationRows();
$pending = $m->pendingMigrations();
$flag = Installer::enableFlag();
$ret = CleanupService::retention();
AdminPage::header('Maintenance', 'maintenance');
?>
<h1 class="h3 mb-3">Maintenance</h1>
<div class="row g-4">
  <div class="col-lg-6">
    <form method="post" class="card card-body mb-3"><?= Csrf::field() ?><input type="hidden" name="action" value="maintenance">
      <h2 class="h6">Maintenance mode</h2>
      <p class="small text-muted">When on, customers see the maintenance page, customer API calls return HTTP 503 <code>MAINTENANCE_MODE</code>, and the app blocks changes. Signed-in admins can still browse the store.</p>
      <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" role="switch" id="mm" name="maintenance_mode" value="1"<?= Settings::bool('maintenance_mode') ? ' checked' : '' ?>><label class="form-check-label" for="mm">Maintenance mode</label></div>
      <button class="btn btn-warning btn-sm" data-confirm="Change maintenance mode?">Apply</button>
    </form>
    <form method="post" class="card card-body mb-3"><?= Csrf::field() ?><input type="hidden" name="action" value="cleanup">
      <h2 class="h6">Retention cleanup</h2>
      <p class="small text-muted mb-2">Deletes expired OTP challenges older than <?= $ret['otp_days'] ?> days, revoked/expired tokens older than <?= $ret['token_days'] ?> days, expired idempotency keys, temp uploads older than <?= $ret['temp_upload_hours'] ?> h, proof <em>files</em> <?= $ret['proof_days'] ?> days after a terminal order/request, and audit entries older than <?= $ret['audit_days'] ?> days. Orders and ledger rows are never deleted. Schedule <code>php bin/cleanup.php</code> daily via cron.</p>
      <button class="btn btn-outline-primary btn-sm" data-confirm="Run retention cleanup now?">Run cleanup</button>
    </form>
  </div>
  <div class="col-lg-6">
    <div class="card card-body mb-3">
      <h2 class="h6">Schema</h2>
      <table class="table table-sm small mb-2"><tbody><?php foreach ($migrations as $id => $r): ?><tr><td class="mono"><?= e($id) ?></td><td><?= e($r['status']) ?></td><td><?= e(Time::display($r['completed_at'])) ?></td></tr><?php endforeach; ?>
      <?php foreach ($pending as $id => $_): ?><tr class="table-warning"><td class="mono"><?= e($id) ?></td><td>pending</td><td></td></tr><?php endforeach; ?></tbody></table>
      <p class="small mb-0"><?= $pending ? count($pending) . ' migration(s) pending — enable the installer in upgrade mode or run <code>php bin/migrate.php</code>.' : 'Up to date.' ?></p>
    </div>
    <div class="card card-body">
      <h2 class="h6">Installer access</h2>
      <?php if ($flag): ?>
        <div class="alert alert-warning small">Installer is enabled in <strong><?= e($flag['mode']) ?></strong> mode until <?= e(gmdate('Y-m-d H:i', (int) $flag['expires_at'])) ?> UTC. It still requires a <em>new</em> one-time setup token. <a href="<?= e(url('install/index.php')) ?>">Open installer</a></div>
        <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="disable_installer"><button class="btn btn-outline-secondary btn-sm">Disable now</button></form>
      <?php else: ?>
        <p class="small text-muted">The installer returns 404 after installation. Enable it for 30 minutes to run upgrades or the destructive reset. Requires your password.</p>
        <form method="post" novalidate><?= Csrf::field() ?><input type="hidden" name="action" value="enable_installer">
          <div class="mb-2"><label class="form-label small" for="imode">Mode</label><select class="form-select form-select-sm" id="imode" name="mode"><option value="upgrade">Upgrade (apply pending migrations)</option><option value="reset">Reset (DELETE ALL DATA)</option></select></div>
          <div class="mb-2"><label class="form-label small" for="ipw">Confirm your password</label><input class="form-control form-control-sm" id="ipw" type="password" name="password" autocomplete="current-password" required></div>
          <button class="btn btn-danger btn-sm" data-confirm="Enable the installer for 30 minutes? Reset mode allows dropping every table — take a backup first.">Enable installer</button>
        </form>
      <?php endif; ?>
      <p class="small text-muted mt-2 mb-0">Private directory: <code><?= e(Config::privateDirInsideDocroot() ? 'storage/private (inside project, .htaccess-protected)' : 'outside the document root') ?></code></p>
    </div>
  </div>
</div>
<?php AdminPage::footer();
