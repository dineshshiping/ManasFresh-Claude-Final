<?php
/** Installer view. Variables come from install/index.php. */
use ManasFresh\Core\Config;
use ManasFresh\Core\Csrf;
use ManasFresh\Services\GstCalculator;

$steps = [1 => 'Requirements', 2 => 'Database', 3 => 'Schema', 4 => 'Administrator', 5 => 'Store settings', 6 => 'Verify & finish'];
$currentStep = (int) substr($view, 4) ?: 0;
$assetBase = '../assets/';
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title>ManasFresh installer</title>
<link rel="stylesheet" href="<?= $e($assetBase) ?>vendor/bootstrap/css/bootstrap.min.css">
<link rel="stylesheet" href="<?= $e($assetBase) ?>css/admin.css">
</head>
<body class="admin">
<main class="container py-4" id="main">
  <h1 class="h3 mb-1"><img src="<?= $e($assetBase) ?>img/logo.svg" alt="" width="36" height="36"> ManasFresh installer</h1>
  <?php if (str_starts_with($view, 'step')): ?>
  <ol class="list-inline small text-muted my-3" aria-label="Installation steps">
    <?php foreach ($steps as $n => $label): ?><li class="list-inline-item<?= $n === $currentStep ? ' fw-bold text-body' : '' ?>"<?= $n === $currentStep ? ' aria-current="step"' : '' ?>><?= $n ?>. <?= $e($label) ?></li><?php endforeach; ?>
  </ol>
  <?php endif; ?>
  <?php if (isset($errors['_'])): ?><div class="alert alert-danger" role="alert"><?= $e($errors['_']) ?></div><?php endif; ?>
  <?php foreach ($messages as $m): ?><div class="small text-muted">• <?= $e($m) ?></div><?php endforeach; ?>

<?php if ($view === 'token'): ?>
  <div class="card card-body mt-3 admin-login">
    <h2 class="h5">Setup token</h2>
    <p class="small">Enter the one-time setup token configured on the server, either in the <code>MANASFRESH_SETUP_TOKEN</code> environment variable or in <code><?= $e(dirname(MF_ROOT) . '/manasfresh-private/setup-token.txt') ?></code> (outside the web root). Generate one with <code>openssl rand -hex 24</code>.</p>
    <form method="post" novalidate><?= Csrf::field() ?>
      <label class="form-label" for="tok">Setup token</label>
      <input class="form-control<?= isset($errors['setup_token']) ? ' is-invalid' : '' ?>" id="tok" name="setup_token" type="password" autocomplete="off" required><?= $err('setup_token') ?>
      <button class="btn btn-success mt-3">Continue</button>
    </form>
  </div>

<?php elseif ($view === 'step1'): ?>
  <div class="card card-body">
    <h2 class="h5">1. Environment requirements</h2>
    <table class="table table-sm small"><tbody>
    <?php foreach ($checks as $c): ?><tr class="<?= $c['ok'] ? '' : ($c['level'] === 'warning' ? 'table-warning' : 'table-danger') ?>"><td><?= $c['ok'] ? '✔' : ($c['level'] === 'warning' ? '⚠' : '✖') ?></td><td><?= $e($c['name']) ?></td><td><?= $e($c['detail']) ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <p class="small text-muted">HTTP checks (rewrite/AllowOverride, Authorization forwarding and denial of config/schema/log/lock files) run in step 6 once the canonical URL is known.</p>
    <form method="post"><?= Csrf::field() ?><button class="btn btn-success"<?= $blocking ? ' disabled' : '' ?>>Continue</button> <a class="btn btn-outline-secondary" href="index.php?step=1">Re-check</a></form>
  </div>

<?php elseif ($view === 'step2'): ?>
  <form method="post" class="card card-body" novalidate><?= Csrf::field() ?>
    <h2 class="h5">2. Database connection &amp; canonical URL</h2>
    <p class="small text-muted">Use an <strong>empty, dedicated</strong> MySQL 5.7+/MariaDB 10.3+ database (utf8mb4). Credentials are written to a private PHP file (mode 0600) <?= Config::privateDirInsideDocroot() ? 'in storage/private (protected by .htaccess; HTTP denial is verified in step 6)' : 'outside the document root' ?>.</p>
    <div class="row g-3">
      <div class="col-md-6"><label class="form-label" for="h">Host</label><input class="form-control" id="h" name="db_host" value="<?= $val('db_host', 'localhost') ?>"><?= $err('db_host') ?></div>
      <div class="col-md-2"><label class="form-label" for="pt">Port</label><input class="form-control" id="pt" name="db_port" value="<?= $val('db_port', '3306') ?>"></div>
      <div class="col-md-4"><label class="form-label" for="n">Database name</label><input class="form-control" id="n" name="db_name" value="<?= $val('db_name') ?>"></div>
      <div class="col-md-6"><label class="form-label" for="u">Username</label><input class="form-control" id="u" name="db_user" autocomplete="off" value="<?= $val('db_user') ?>"></div>
      <div class="col-md-6"><label class="form-label" for="pw">Password</label><input class="form-control" id="pw" name="db_pass" type="password" autocomplete="new-password"></div>
      <div class="col-md-8"><label class="form-label" for="bu">Canonical base URL</label><input class="form-control<?= isset($errors['base_url']) ? ' is-invalid' : '' ?>" id="bu" name="base_url" value="<?= $val('base_url', $suggestBaseUrl()) ?>"><?= $err('base_url') ?><div class="form-text">Scheme, host, optional port and sub-directory, e.g. <code>https://example.com/shop</code>. Suggested from this request — please confirm.</div></div>
      <div class="col-md-4"><label class="form-label" for="env">Environment</label><select class="form-select" id="env" name="app_env"><?php foreach (Config::ENVIRONMENTS as $en): ?><option<?= ($_POST['app_env'] ?? 'production') === $en ? ' selected' : '' ?>><?= $e($en) ?></option><?php endforeach; ?></select></div>
      <div class="col-12"><label class="form-label" for="tp">Trusted reverse proxies (optional, comma-separated IPs/CIDRs)</label><input class="form-control" id="tp" name="trusted_proxies" value="<?= $val('trusted_proxies') ?>"><div class="form-text">X-Forwarded-For/Proto are honoured only from these addresses.</div></div>
    </div>
    <button class="btn btn-success mt-3">Test connection &amp; save</button>
  </form>

<?php elseif ($view === 'step3'): ?>
  <form method="post" class="card card-body"><?= Csrf::field() ?>
    <h2 class="h5">3. Database schema</h2>
    <p class="small">Current state: <strong><?= $e($state['state']) ?></strong>. <?php if ($state['missing_tables']): ?>Missing tables: <?= $e(implode(', ', $state['missing_tables'])) ?>.<?php endif; ?></p>
    <?php if ($state['state'] === 'foreign'): ?><div class="alert alert-warning small">This database already has tables that this installer did not create. Use an empty dedicated database. The installer never drops existing data.</div><?php endif; ?>
    <p class="small text-muted">Runs the non-destructive <code>schema.sql</code> (CREATE only), then <code>seed.sql</code> once, then pending migrations. MySQL DDL commits implicitly, so this is <strong>not atomic</strong>: each statement is verified via information_schema and recorded in <code>schema_migrations</code>. If it stops part-way, fix the reported cause and click the button again — completed steps are skipped.</p>
    <?php foreach (($state['migrations'] ?? []) as $id => $r): if ($r['status'] !== 'applied'): ?><div class="alert alert-warning small"><?= $e($id) ?>: <?= $e($r['status']) ?> — <?= $e($r['error_message']) ?></div><?php endif; endforeach; ?>
    <button class="btn btn-success"<?= $state['state'] === 'foreign' ? ' disabled' : '' ?>><?= $state['state'] === 'partial' ? 'Resume installation' : 'Create schema' ?></button>
  </form>

<?php elseif ($view === 'step4'): ?>
  <form method="post" class="card card-body" novalidate><?= Csrf::field() ?>
    <h2 class="h5">4. Administrator account</h2>
    <?php if ($adminExists): ?><p>An administrator account already exists.</p><?php else: ?>
    <div class="row g-3">
      <div class="col-md-6"><label class="form-label" for="an">Name</label><input class="form-control" id="an" name="name" value="<?= $val('name') ?>"><?= $err('name') ?></div>
      <div class="col-md-6"><label class="form-label" for="ae">Email (sign-in)</label><input class="form-control" id="ae" name="email" type="email" value="<?= $val('email') ?>"><?= $err('email') ?></div>
      <div class="col-md-4"><label class="form-label" for="ap">Mobile (E.164)</label><input class="form-control" id="ap" name="phone" placeholder="+919876543210" value="<?= $val('phone') ?>"><?= $err('phone') ?></div>
      <div class="col-md-4"><label class="form-label" for="apw">Password (≥12, letters + digits)</label><input class="form-control" id="apw" name="password" type="password" autocomplete="new-password"><?= $err('password') ?></div>
      <div class="col-md-4"><label class="form-label" for="apc">Confirm password</label><input class="form-control" id="apc" name="password_confirm" type="password" autocomplete="new-password"><?= $err('password_confirm') ?></div>
    </div>
    <?php endif; ?>
    <button class="btn btn-success mt-3"><?= $adminExists ? 'Continue' : 'Create administrator' ?></button>
  </form>

<?php elseif ($view === 'step5'): $cur = static fn (string $k, string $d = '') => $e(is_string($_POST[$k] ?? null) ? $_POST[$k] : ($current[$k] ?? $d)); $chk = static fn (string $k) => (isset($_POST[$k]) || (!$_POST && ($current[$k] ?? '0') === '1')) ? ' checked' : ''; ?>
  <form method="post" class="card card-body" novalidate><?= Csrf::field() ?>
    <h2 class="h5">5. Store &amp; app settings</h2>
    <?php if (isset($errors['payment'])): ?><div class="alert alert-danger small"><?= $e($errors['payment']) ?></div><?php endif; ?>
    <h3 class="h6 mt-2">Site</h3>
    <div class="row g-3">
      <div class="col-md-6"><label class="form-label" for="bu">Canonical base URL</label><input class="form-control" id="bu" name="base_url" value="<?= $cur('base_url', Config::baseUrl()) ?>"><?= $err('base_url') ?></div>
      <div class="col-md-3"><label class="form-label" for="env">Environment</label><select class="form-select" id="env" name="app_env"><?php foreach (Config::ENVIRONMENTS as $en): ?><option<?= ($_POST['app_env'] ?? Config::env()) === $en ? ' selected' : '' ?>><?= $e($en) ?></option><?php endforeach; ?></select><?= $err('app_env') ?></div>
      <div class="col-md-3"><label class="form-label" for="tz">Store timezone (IANA)</label><input class="form-control" id="tz" name="timezone" list="tzlist" value="<?= $cur('timezone', 'Asia/Kolkata') === 'UTC' ? 'Asia/Kolkata' : $cur('timezone', 'Asia/Kolkata') ?>"><datalist id="tzlist"><option>Asia/Kolkata</option><option>UTC</option></datalist><?= $err('timezone') ?></div>
      <div class="col-md-4"><label class="form-label" for="sn">Store name</label><input class="form-control" id="sn" name="site_name" value="<?= $cur('site_name', 'ManasFresh') ?>"><?= $err('site_name') ?></div>
      <div class="col-md-4"><label class="form-label" for="st">Tagline</label><input class="form-control" id="st" name="site_tagline" value="<?= $cur('site_tagline') ?>"></div>
      <div class="col-md-4"><label class="form-label" for="se">Contact email</label><input class="form-control" id="se" name="site_email" value="<?= $cur('site_email') ?>"><?= $err('site_email') ?></div>
      <div class="col-md-4"><label class="form-label" for="sp">Contact phone</label><input class="form-control" id="sp" name="site_phone" value="<?= $cur('site_phone') ?>"><?= $err('site_phone') ?></div>
      <div class="col-md-8"><label class="form-label" for="sa">Address</label><input class="form-control" id="sa" name="site_address" value="<?= $cur('site_address') ?>"></div>
    </div>
    <h3 class="h6 mt-4">Seller (invoices)</h3>
    <div class="row g-3">
      <div class="col-md-5"><label class="form-label" for="sl">Seller legal name</label><input class="form-control" id="sl" name="seller_legal_name" value="<?= $cur('seller_legal_name') ?>"><?= $err('seller_legal_name') ?></div>
      <div class="col-md-4"><label class="form-label" for="ss">Seller state</label><select class="form-select" id="ss" name="seller_state"><option value="">Choose…</option><?php foreach (GstCalculator::INDIAN_STATES as $s): ?><option<?= ($_POST['seller_state'] ?? $current['seller_state'] ?? '') === $s ? ' selected' : '' ?>><?= $e($s) ?></option><?php endforeach; ?></select><?= $err('seller_state') ?></div>
      <div class="col-md-3"><label class="form-label" for="sg">GSTIN (optional)</label><input class="form-control" id="sg" name="seller_gstin" maxlength="15" value="<?= $cur('seller_gstin') ?>"><?= $err('seller_gstin') ?><div class="form-text">Blank → documents are “Order Receipt”.</div></div>
    </div>
    <h3 class="h6 mt-4">OTP provider</h3>
    <div class="row g-3">
      <div class="col-md-4"><label class="form-label" for="om">Mode</label><select class="form-select" id="om" name="otp_mode"><?php foreach (['firebase' => 'Firebase phone auth', 'sms_webhook' => 'SMS gateway webhook', 'dummy' => 'Dummy (development/staging only)'] as $k => $l): ?><option value="<?= $k ?>"<?= ($_POST['otp_mode'] ?? $current['otp_mode'] ?? '') === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select><?= $err('otp_mode') ?></div>
      <div class="col-md-2"><label class="form-label" for="do">Dummy OTP</label><input class="form-control" id="do" name="dummy_otp" inputmode="numeric" maxlength="6" autocomplete="off"><?= $err('dummy_otp') ?></div>
      <div class="col-md-3"><label class="form-label" for="fp">Firebase project ID</label><input class="form-control" id="fp" name="firebase_project_id" value="<?= $cur('firebase_project_id') ?>"><?= $err('firebase_project_id') ?></div>
      <div class="col-md-3"><label class="form-label" for="fa">Firebase auth domain</label><input class="form-control" id="fa" name="firebase_auth_domain" value="<?= $cur('firebase_auth_domain') ?>"></div>
      <div class="col-md-3"><label class="form-label" for="fk">Firebase Web API key (public)</label><input class="form-control" id="fk" name="firebase_web_api_key" value="<?= $cur('firebase_web_api_key') ?>"></div>
      <div class="col-md-3"><label class="form-label" for="fi">Firebase web app ID</label><input class="form-control" id="fi" name="firebase_app_id" value="<?= $cur('firebase_app_id') ?>"></div>
      <div class="col-md-4"><label class="form-label" for="wu">SMS webhook URL (https)</label><input class="form-control" id="wu" name="sms_webhook_url" value="<?= $cur('sms_webhook_url') ?>"><?= $err('sms_webhook_url') ?></div>
      <div class="col-md-2"><label class="form-label" for="wt">SMS token</label><input class="form-control" id="wt" name="sms_webhook_token" type="password" autocomplete="off"><?= $err('sms_webhook_token') ?></div>
    </div>
    <h3 class="h6 mt-4">Payment methods <span class="small text-muted fw-normal">(enabled only when their configuration is valid)</span></h3>
    <div class="row g-3">
      <div class="col-md-3 form-check ms-2"><input class="form-check-input" type="checkbox" id="we" name="wallet_enabled" value="1"<?= $chk('wallet_enabled') ?>><label class="form-check-label" for="we">Wallet</label></div>
      <div class="col-md-3 form-check"><input class="form-check-input" type="checkbox" id="ue" name="upi_enabled" value="1"<?= $chk('upi_enabled') ?>><label class="form-check-label" for="ue">UPI</label></div>
      <div class="col-md-3 form-check"><input class="form-check-input" type="checkbox" id="be" name="bank_enabled" value="1"<?= $chk('bank_enabled') ?>><label class="form-check-label" for="be">Bank transfer</label></div>
      <div class="col-md-2 form-check"><input class="form-check-input" type="checkbox" id="ce" name="cod_enabled" value="1"<?= $chk('cod_enabled') ?>><label class="form-check-label" for="ce">Cash on delivery</label><?= $err('cod_enabled') ?></div>
      <div class="col-md-4"><label class="form-label" for="ui">UPI ID</label><input class="form-control" id="ui" name="upi_id" value="<?= $cur('upi_id') ?>"><?= $err('upi_id') ?></div>
      <div class="col-md-3"><label class="form-label" for="un">UPI phone (optional)</label><input class="form-control" id="un" name="upi_number" value="<?= $cur('upi_number') ?>"></div>
      <div class="col-md-5"></div>
      <div class="col-md-3"><label class="form-label" for="bn">Bank name</label><input class="form-control" id="bn" name="bank_name" value="<?= $cur('bank_name') ?>"></div>
      <div class="col-md-3"><label class="form-label" for="ban">Account holder</label><input class="form-control" id="ban" name="bank_account_name" value="<?= $cur('bank_account_name') ?>"><?= $err('bank_account_name') ?></div>
      <div class="col-md-3"><label class="form-label" for="bac">Account number</label><input class="form-control" id="bac" name="bank_account_number" autocomplete="off" value="<?= $cur('bank_account_number') ?>"><?= $err('bank_account_number') ?></div>
      <div class="col-md-3"><label class="form-label" for="bif">IFSC</label><input class="form-control" id="bif" name="bank_ifsc" value="<?= $cur('bank_ifsc') ?>"><?= $err('bank_ifsc') ?></div>
    </div>
    <h3 class="h6 mt-4">Starter shipping rates</h3>
    <div class="table-responsive"><table class="table table-sm small rates-table"><thead><tr><th>Zone</th><th>Slab (kg)</th><th>Prepaid ₹</th><th>COD ₹</th><th>Extra/kg (prepaid/COD)</th><th>COD fee</th><th>Minimum</th></tr></thead><tbody>
      <?php foreach ($rates as $r): ?><tr><td><?= $e($r['zone_name']) ?></td><td><?= $e($r['slab_kg']) ?></td>
        <td><input class="form-control form-control-sm" name="rates[<?= (int) $r['id'] ?>][prepaid_rate]" value="<?= $e($_POST['rates'][$r['id']]['prepaid_rate'] ?? $r['prepaid_rate']) ?>" aria-label="Prepaid rate"></td>
        <td><input class="form-control form-control-sm" name="rates[<?= (int) $r['id'] ?>][cod_rate]" value="<?= $e($_POST['rates'][$r['id']]['cod_rate'] ?? $r['cod_rate']) ?>" aria-label="COD rate"></td>
        <td><?= $e($r['prepaid_extra_per_kg']) ?> / <?= $e($r['cod_extra_per_kg']) ?></td><td><?= $e($r['cod_handling_fee']) ?></td><td><?= $e($r['minimum_shipping_charge']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?= $err('rates') ?>
    <label class="form-label" for="spin">Starter pincodes (optional; required for COD): <code>pincode,zone(1=Local,2=Regional,3=Fallback),cod(0/1),city,state</code></label>
    <textarea class="form-control mono" id="spin" name="starter_pincodes" rows="3"><?= $val('starter_pincodes') ?></textarea><?= $err('starter_pincodes') ?>
    <button class="btn btn-success mt-3">Save settings</button>
  </form>

<?php elseif ($view === 'step6'): ?>
  <form method="post" class="card card-body"><?= Csrf::field() ?>
    <h2 class="h5">6. Final verification</h2>
    <table class="table table-sm small"><tbody>
    <?php foreach ($checks as $c): ?><tr class="<?= $c['ok'] ? '' : 'table-danger' ?>"><td><?= $c['ok'] ? '✔' : '✖' ?></td><td><?= $e($c['name']) ?></td><td><?= $e($c['detail']) ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <p class="small text-muted">Installation is complete only when every check passes. The lock file is written atomically; concurrent attempts cannot both complete.</p>
    <div class="d-flex gap-2"><button class="btn btn-success"<?= $allOk ? '' : ' disabled' ?>>Complete installation</button><a class="btn btn-outline-secondary" href="index.php?step=6">Re-run checks</a><a class="btn btn-outline-secondary" href="index.php?step=5">Back to settings</a></div>
  </form>

<?php elseif ($view === 'done'): ?>
  <div class="card card-body">
    <h2 class="h5"><?= !empty($completedHere) ? 'Installation complete' : 'Already installed' ?></h2>
    <p>The installer is now disabled and returns 404. <?= is_file(Config::setupTokenFile()) ? '' : 'The setup token file has been removed; an environment-variable token cannot be reused.' ?></p>
    <a class="btn btn-success" href="../admin/login.php">Go to admin sign-in</a>
  </div>

<?php elseif ($view === 'installed'): ?>
  <div class="card card-body">
    <h2 class="h5">Installed — maintenance access (<?= $e($flag['mode'] ?? '') ?> mode)</h2>
    <?php if (($flag['mode'] ?? '') === 'upgrade'): ?>
      <p class="small"><?= $pending ? count($pending) . ' pending migration(s): ' . $e(implode(', ', array_keys($pending))) : 'No pending migrations.' ?> Upgrades never run seed.sql or reset.sql and never overwrite existing settings.</p>
      <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="upgrade"><button class="btn btn-success"<?= $pending ? '' : ' disabled' ?>>Apply migrations</button></form>
    <?php else: ?>
      <p class="small">Reset mode is enabled. <a href="reset.php">Open the database reset page</a> (destructive).</p>
    <?php endif; ?>
  </div>
<?php endif; ?>
</main>
</body>
</html>
