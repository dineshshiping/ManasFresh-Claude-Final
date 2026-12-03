<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Config;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Settings;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\AuditLogger;
use ManasFresh\Services\GstCalculator;
use ManasFresh\Services\SettingsService;

$admin = AdminPage::start();
$group = is_string($_GET['group'] ?? null) && isset(SettingsService::GROUPS[$_GET['group']]) ? $_GET['group'] : 'general';
if (AdminPage::isPost()) {
    AdminPage::handle(static function () use ($group, $admin): void {
        [$b, $a] = SettingsService::update($group, $_POST);
        if ($a !== []) {
            AuditLogger::log($admin, 'settings.updated', 'settings', $group, $b, $a);
        }
    }, 'Settings saved.', 'admin/settings.php?group=' . $group);
}
$all = Settings::all();
$labels = [
    'site_name' => 'Store name', 'site_tagline' => 'Tagline', 'site_email' => 'Contact email', 'site_phone' => 'Contact phone', 'site_address' => 'Address',
    'about_us_content' => 'About Us content (HTML, sanitized)', 'timezone' => 'Store timezone (display & invoices)', 'low_stock_threshold' => 'Low-stock threshold',
    'customer_panel_enabled' => 'Customer accounts enabled', 'maintenance_mode' => 'Maintenance mode', 'gst_enabled' => 'GST calculation enabled',
    'seller_legal_name' => 'Seller legal name', 'seller_gstin' => 'Seller GSTIN (blank → "Order Receipt")', 'seller_state' => 'Seller state',
    'wallet_enabled' => 'Wallet payments', 'wallet_min_addition' => 'Minimum recharge (₹)', 'wallet_max_addition' => 'Maximum recharge (₹)',
    'upi_enabled' => 'UPI payments', 'upi_id' => 'UPI ID', 'upi_number' => 'UPI phone number', 'bank_enabled' => 'Bank transfer payments',
    'bank_name' => 'Bank name', 'bank_account_name' => 'Account holder', 'bank_account_number' => 'Account number', 'bank_ifsc' => 'IFSC', 'cod_enabled' => 'Cash on delivery',
    'otp_mode' => 'OTP provider', 'dummy_otp' => 'Dummy OTP (development/staging only)', 'otp_expiry_minutes' => 'OTP expiry (minutes)',
    'otp_resend_cooldown_seconds' => 'Resend cooldown (seconds)', 'otp_max_per_phone_per_hour' => 'Max OTPs per phone per hour', 'otp_max_per_ip_per_hour' => 'Max OTPs per IP per hour',
    'otp_max_verify_attempts' => 'Max verification attempts', 'firebase_project_id' => 'Firebase project ID', 'firebase_auth_domain' => 'Firebase auth domain',
    'firebase_web_api_key' => 'Firebase Web API key (public)', 'firebase_app_id' => 'Firebase web app ID', 'firebase_api_key' => 'Firebase server API key (secret, optional)',
    'sms_webhook_url' => 'SMS gateway webhook URL', 'sms_webhook_token' => 'SMS gateway token', 'sms_sender_id' => 'SMS sender ID',
    'smtp_enabled' => 'SMTP enabled', 'smtp_host' => 'SMTP host', 'smtp_port' => 'SMTP port', 'smtp_username' => 'SMTP username', 'smtp_password' => 'SMTP password',
    'smtp_encryption' => 'Encryption (tls/ssl/none)', 'smtp_from_email' => 'From email', 'smtp_from_name' => 'From name',
    'retention_otp_days' => 'Expired OTP challenges (days)', 'retention_token_days' => 'Revoked/expired tokens (days)', 'retention_temp_upload_hours' => 'Abandoned temp uploads (hours)',
    'retention_proof_days' => 'Payment proof files after terminal order (days)', 'retention_audit_days' => 'Audit logs (days, minimum 365)',
];
AdminPage::header('Settings', 'settings');
?>
<h1 class="h3 mb-3">Settings</h1>
<ul class="nav nav-tabs mb-3"><?php foreach (array_keys(SettingsService::GROUPS) as $g): ?><li class="nav-item"><a class="nav-link<?= $g === $group ? ' active' : '' ?>" href="<?= e(url('admin/settings.php', ['group' => $g])) ?>"><?= e(ucfirst($g)) ?></a></li><?php endforeach; ?></ul>
<?php if ($group === 'smtp'): ?><div class="alert alert-info small">SMTP values are stored for operator use; this version does not send email.</div><?php endif; ?>
<?php if ($group === 'otp'): ?><div class="alert alert-info small">Environment: <strong><?= e(Config::env()) ?></strong>. Dummy OTP is refused in production. Firebase uses the client SDK on web/app and the server verifies the ID token. The SMS webhook receives <code>POST {to, message, sender_id}</code> with <code>Authorization: Bearer &lt;token&gt;</code>; any 2xx counts as delivered.</div><?php endif; ?>
<form method="post" class="card card-body" novalidate><?= Csrf::field() ?>
  <div class="row g-3">
  <?php foreach (SettingsService::GROUPS[$group] as $key): if (!isset($all[$key])) { continue; } $type = $all[$key]['type']; $val = AdminPage::old($key, (string) $all[$key]['value']); $label = $labels[$key] ?? $key; ?>
    <?php if ($type === 'boolean'): ?>
      <div class="col-md-4"><div class="form-check form-switch"><input class="form-check-input<?= AdminPage::invalid($key) ?>" type="checkbox" role="switch" id="s_<?= $key ?>" name="<?= $key ?>" value="1"<?= $val === '1' ? ' checked' : '' ?>><label class="form-check-label" for="s_<?= $key ?>"><?= e($label) ?></label><?= AdminPage::fieldError($key) ?></div></div>
    <?php elseif ($key === 'about_us_content'): ?>
      <div class="col-12"><label class="form-label" for="s_<?= $key ?>"><?= e($label) ?></label><textarea class="form-control mono" id="s_<?= $key ?>" name="<?= $key ?>" rows="6"><?= e($val) ?></textarea></div>
    <?php elseif ($key === 'seller_state'): ?>
      <div class="col-md-4"><label class="form-label" for="s_<?= $key ?>"><?= e($label) ?></label><select class="form-select<?= AdminPage::invalid($key) ?>" id="s_<?= $key ?>" name="<?= $key ?>"><option value="">Choose…</option><?php foreach (GstCalculator::INDIAN_STATES as $st): ?><option<?= $val === $st ? ' selected' : '' ?>><?= e($st) ?></option><?php endforeach; ?></select><?= AdminPage::fieldError($key) ?></div>
    <?php elseif ($key === 'otp_mode'): ?>
      <div class="col-md-4"><label class="form-label" for="s_<?= $key ?>"><?= e($label) ?></label><select class="form-select<?= AdminPage::invalid($key) ?>" id="s_<?= $key ?>" name="<?= $key ?>"><?php foreach (['disabled' => 'Disabled', 'firebase' => 'Firebase phone auth', 'sms_webhook' => 'SMS gateway webhook', 'dummy' => 'Dummy (non-production only)'] as $k => $l): ?><option value="<?= $k ?>"<?= $val === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select><?= AdminPage::fieldError($key) ?></div>
    <?php elseif ($type === 'password'): ?>
      <div class="col-md-4"><label class="form-label" for="s_<?= $key ?>"><?= e($label) ?></label><input class="form-control<?= AdminPage::invalid($key) ?>" type="password" autocomplete="new-password" id="s_<?= $key ?>" name="<?= $key ?>" placeholder="<?= $all[$key]['value'] !== '' && $all[$key]['value'] !== null ? '•••••••• (set — leave blank to keep)' : 'Not set' ?>"><?= AdminPage::fieldError($key) ?></div>
    <?php else: ?>
      <div class="col-md-4"><label class="form-label" for="s_<?= $key ?>"><?= e($label) ?></label><input class="form-control<?= AdminPage::invalid($key) ?>" id="s_<?= $key ?>" name="<?= $key ?>" value="<?= e(Settings::isSensitive($key) && !AdminPage::$old ? $val : $val) ?>"<?= $key === 'bank_account_number' ? ' autocomplete="off"' : '' ?>><?= AdminPage::fieldError($key) ?></div>
    <?php endif; ?>
  <?php endforeach; ?>
  </div>
  <div class="mt-3"><button class="btn btn-success" data-confirm="Save these settings? Changes are recorded in the audit log.">Save settings</button></div>
</form>
<p class="small text-muted mt-3">Canonical URL (<?= e(Config::baseUrl()) ?>) and environment (<?= e(Config::env()) ?>) live in the private config file and are changed by the installer, not here. The app secret is never displayed.</p>
<?php AdminPage::footer();
