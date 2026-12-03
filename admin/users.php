<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Time;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\AuditLogger;
use ManasFresh\Services\TokenService;
use ManasFresh\Services\UserService;
use ManasFresh\Services\WalletService;

$admin = AdminPage::start();
$id = AdminPage::intParam('id', false);

if (AdminPage::isPost() && $id !== null) {
    $action = (string) AdminPage::post('action');
    AdminPage::handle(static function () use ($action, $id, $admin): void {
        switch ($action) {
            case 'status':
                [$b, $a] = UserService::setStatus($id, (string) AdminPage::post('status'), (int) $admin['id']);
                AuditLogger::log($admin, 'user.status_changed', 'user', $id, ['status' => $b['status']], ['status' => $a['status']]);
                break;
            case 'anonymize':
                [$b, $a] = UserService::anonymize($id, (int) $admin['id']);
                AuditLogger::log($admin, 'user.anonymized', 'user', $id, ['status' => $b['status']], ['status' => $a['status']]);
                break;
            case 'revoke_tokens':
                $n = TokenService::revokeAllForUser($id);
                AuditLogger::log($admin, 'user.tokens_revoked', 'user', $id, null, ['revoked' => $n]);
                break;
            case 'wallet_adjust':
                $type = (string) AdminPage::post('type');
                if (!in_array($type, ['credit', 'debit'], true)) {
                    throw ApiException::validation(['type' => 'Choose credit or debit.']);
                }
                try {
                    $amount = Money::toPaise((string) AdminPage::post('amount'));
                } catch (\InvalidArgumentException) {
                    throw ApiException::validation(['amount' => 'Enter a valid amount.']);
                }
                $tx = WalletService::manualAdjust($id, $type, $amount, (string) AdminPage::post('reason'), $admin);
                AuditLogger::log($admin, 'wallet.manual_override', 'user', $id, ['balance' => $tx['balance_before']], ['balance' => $tx['balance_after'], 'type' => $type, 'amount' => $tx['amount'], 'reason' => AdminPage::post('reason')]);
                break;
            default:
                throw ApiException::validation([], 'Unknown action.');
        }
    }, 'Saved.', 'admin/users.php?id=' . $id);
}

if ($id !== null) {
    $u = UserService::find($id);
    if ($u === null) {
        http_response_code(404);
        exit('User not found.');
    }
    $orders = Database::all('SELECT id, order_number, final_amount, order_status, payment_status, created_at FROM orders WHERE user_id = ? ORDER BY id DESC LIMIT 20', [$id]);
    $tx = Database::all('SELECT * FROM wallet_transactions WHERE user_id = ? ORDER BY id DESC LIMIT 20', [$id]);
    $addresses = Database::all('SELECT * FROM addresses WHERE user_id = ? ORDER BY is_default DESC, id DESC', [$id]);
    AdminPage::header('User #' . $id, 'users');
    ?>
    <a href="<?= e(url('admin/users.php')) ?>" class="small">← All users</a>
    <h1 class="h3 my-3"><?= e($u['name'] ?: 'Customer') ?> <span class="badge text-bg-<?= $u['status'] === 'active' ? 'success' : 'secondary' ?> fs-6"><?= e($u['status']) ?></span><?= (int) $u['is_admin'] === 1 ? ' <span class="badge text-bg-dark fs-6">admin</span>' : '' ?></h1>
    <div class="row g-4">
      <div class="col-lg-4">
        <div class="card card-body small mb-3">
          <div>Phone: <strong><?= e($u['phone']) ?></strong></div><div>Email: <?= e($u['email'] ?: '—') ?></div>
          <div>Wallet: <strong><?= e(inr($u['wallet_balance'])) ?></strong></div>
          <div>Joined: <?= e(Time::display($u['created_at'])) ?></div><div>Last login: <?= e(Time::display($u['last_login_at']) ?: '—') ?></div>
          <div>Active app tokens: <?= TokenService::activeCount($id) ?></div>
        </div>
        <form method="post" class="card card-body mb-3"><?= Csrf::field() ?><input type="hidden" name="action" value="status">
          <label class="form-label small" for="ustatus">Account status</label>
          <div class="input-group input-group-sm"><select class="form-select" id="ustatus" name="status"><?php foreach (['active', 'inactive', 'blocked'] as $s): ?><option<?= $u['status'] === $s ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select><button class="btn btn-primary" data-confirm="Change this user's status? Blocking signs them out everywhere.">Update</button></div>
        </form>
        <form method="post" class="card card-body mb-3"><?= Csrf::field() ?><input type="hidden" name="action" value="wallet_adjust">
          <h2 class="h6">Manual wallet adjustment</h2>
          <div class="row g-2">
            <div class="col-5"><select class="form-select form-select-sm" name="type" aria-label="Type"><option value="credit">Credit</option><option value="debit">Debit</option></select></div>
            <div class="col-7"><input class="form-control form-control-sm<?= AdminPage::invalid('amount') ?>" name="amount" placeholder="Amount" inputmode="decimal" aria-label="Amount"><?= AdminPage::fieldError('amount') ?></div>
            <div class="col-12"><input class="form-control form-control-sm<?= AdminPage::invalid('reason') ?>" name="reason" placeholder="Reason (required, audited)" maxlength="400" aria-label="Reason"><?= AdminPage::fieldError('reason') ?></div>
          </div>
          <button class="btn btn-warning btn-sm mt-2" data-confirm="Apply this manual wallet adjustment? It is recorded in the ledger and audit log.">Apply</button>
        </form>
        <div class="card card-body">
          <form method="post" class="mb-2"><?= Csrf::field() ?><input type="hidden" name="action" value="revoke_tokens"><button class="btn btn-outline-secondary btn-sm w-100" data-confirm="Sign this user out of all app devices?">Revoke all app tokens</button></form>
          <?php if ((int) $u['is_admin'] === 0 && !str_starts_with($u['phone'], '+0')): ?>
          <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="anonymize"><button class="btn btn-outline-danger btn-sm w-100" data-confirm="Anonymize this account? Personal data, addresses and cart are removed; orders and ledger stay for legal records. This cannot be undone." data-confirm-label="Anonymize">Deactivate &amp; anonymize</button></form>
          <?php endif; ?>
        </div>
      </div>
      <div class="col-lg-8">
        <div class="card card-body mb-3"><h2 class="h6">Orders</h2>
          <?php if ($orders): ?><table class="table table-sm mb-0"><tbody><?php foreach ($orders as $o): ?><tr><td><a href="<?= e(url('admin/order.php', ['id' => $o['id']])) ?>"><?= e($o['order_number']) ?></a></td><td><?= e($o['order_status']) ?></td><td><?= e($o['payment_status']) ?></td><td class="text-end"><?= e(inr($o['final_amount'])) ?></td><td class="small text-muted"><?= e(Time::display($o['created_at'])) ?></td></tr><?php endforeach; ?></tbody></table><?php else: ?><p class="text-muted small mb-0">No orders.</p><?php endif; ?>
        </div>
        <div class="card card-body mb-3"><h2 class="h6">Wallet ledger (latest 20)</h2>
          <?php if ($tx): ?><table class="table table-sm mb-0"><tbody><?php foreach ($tx as $t): ?><tr><td class="small"><?= e(Time::display($t['created_at'])) ?></td><td><?= e($t['description']) ?></td><td class="text-end <?= $t['type'] === 'credit' ? 'text-success' : 'text-danger' ?>"><?= $t['type'] === 'credit' ? '+' : '−' ?><?= e(inr($t['amount'])) ?></td><td class="text-end"><?= e(inr($t['balance_after'])) ?></td></tr><?php endforeach; ?></tbody></table><?php else: ?><p class="text-muted small mb-0">No transactions.</p><?php endif; ?>
        </div>
        <div class="card card-body"><h2 class="h6">Addresses</h2>
          <?php foreach ($addresses as $a): ?><div class="small border-bottom py-1"><?= e($a['name']) ?>, <?= e($a['address_line1']) ?>, <?= e($a['city']) ?>, <?= e($a['state']) ?> — <?= e($a['pincode']) ?><?= (int) $a['is_default'] ? ' <span class="badge text-bg-success">default</span>' : '' ?></div><?php endforeach; ?>
          <?php if (!$addresses): ?><p class="text-muted small mb-0">No addresses.</p><?php endif; ?>
        </div>
      </div>
    </div>
    <?php
    AdminPage::footer();
    exit;
}

[$page, $size] = AdminPage::page();
$filters = ['q' => is_string($_GET['q'] ?? null) ? mb_substr($_GET['q'], 0, 100) : '', 'status' => $_GET['status'] ?? '', 'role' => $_GET['role'] ?? ''];
[$rows, $total] = UserService::adminList($filters, $page, $size);
AdminPage::header('Users', 'users');
?>
<h1 class="h3 mb-3">Users</h1>
<form class="row g-2 mb-3" method="get">
  <div class="col-md-4"><label class="visually-hidden" for="q">Search</label><input class="form-control form-control-sm" id="q" name="q" placeholder="Name, email or phone" value="<?= e($filters['q']) ?>"></div>
  <div class="col-md-2"><label class="visually-hidden" for="st">Status</label><select class="form-select form-select-sm" id="st" name="status"><option value="">Any status</option><?php foreach (['active', 'inactive', 'blocked'] as $s): ?><option<?= $filters['status'] === $s ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
  <div class="col-md-2"><label class="visually-hidden" for="rl">Role</label><select class="form-select form-select-sm" id="rl" name="role"><option value="">Any role</option><option value="customer"<?= $filters['role'] === 'customer' ? ' selected' : '' ?>>Customers</option><option value="admin"<?= $filters['role'] === 'admin' ? ' selected' : '' ?>>Admins</option></select></div>
  <div class="col-md-2"><button class="btn btn-sm btn-primary">Filter</button></div>
</form>
<div class="table-responsive"><table class="table table-sm table-hover bg-white">
  <thead><tr><th>ID</th><th>Name</th><th>Phone</th><th>Email</th><th>Status</th><th class="text-end">Wallet</th><th>Joined</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $u): ?>
    <tr><td><?= (int) $u['id'] ?></td><td><a href="<?= e(url('admin/users.php', ['id' => $u['id']])) ?>"><?= e($u['name'] ?: '(no name)') ?></a><?= (int) $u['is_admin'] ? ' <span class="badge text-bg-dark">admin</span>' : '' ?></td><td><?= e($u['phone']) ?></td><td><?= e($u['email'] ?: '—') ?></td><td><?= e($u['status']) ?></td><td class="text-end"><?= e(inr($u['wallet_balance'])) ?></td><td class="small"><?= e(Time::display($u['created_at'], 'd M Y')) ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="7" class="text-center text-muted py-4">No users found.</td></tr><?php endif; ?>
  </tbody>
</table></div>
<?= AdminPage::pager($total, $page, $size, array_filter($filters)) ?>
<?php AdminPage::footer();
