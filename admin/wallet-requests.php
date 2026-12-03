<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Time;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\AuditLogger;
use ManasFresh\Services\WalletService;

$admin = AdminPage::start();
if (AdminPage::isPost()) {
    $action = (string) AdminPage::post('action');
    $id = (int) AdminPage::intParam('request_id');
    AdminPage::handle(static function () use ($action, $id, $admin): void {
        if ($action === 'approve') {
            [$b, $a, $tx] = WalletService::approveRequest($id, $admin, AdminPage::post('admin_notes') ?: null);
            AuditLogger::log($admin, 'wallet.request_approved', 'wallet_request', $id, ['status' => $b['status']], ['status' => $a['status'], 'amount' => $a['amount'], 'ledger_id' => $tx['id']]);
        } elseif ($action === 'reject') {
            [$b, $a] = WalletService::rejectRequest($id, $admin, (string) AdminPage::post('admin_notes'));
            AuditLogger::log($admin, 'wallet.request_rejected', 'wallet_request', $id, ['status' => $b['status']], ['status' => $a['status'], 'reason' => $a['admin_notes']]);
        } else {
            throw ApiException::validation([], 'Unknown action.');
        }
    }, 'Wallet request updated.', 'admin/wallet-requests.php');
}
$tab = ($_GET['tab'] ?? '') === 'reconcile' ? 'reconcile' : 'requests';
$status = in_array($_GET['status'] ?? 'pending', ['pending', 'approved', 'rejected', 'all'], true) ? ($_GET['status'] ?? 'pending') : 'pending';
[$page, $size] = AdminPage::page();
$where = $status === 'all' ? '1=1' : 'r.status = ?';
$params = $status === 'all' ? [] : [$status];
$total = (int) Database::value("SELECT COUNT(*) FROM wallet_requests r WHERE $where", $params);
$rows = Database::all("SELECT r.*, u.name, u.phone FROM wallet_requests r JOIN users u ON u.id = r.user_id WHERE $where ORDER BY r.id DESC LIMIT ? OFFSET ?", [...$params, $size, ($page - 1) * $size]);
AdminPage::header('Wallet requests', 'wallet');
?>
<h1 class="h3 mb-3">Wallet</h1>
<ul class="nav nav-tabs mb-3"><li class="nav-item"><a class="nav-link<?= $tab === 'requests' ? ' active' : '' ?>" href="<?= e(url('admin/wallet-requests.php')) ?>">Recharge requests</a></li><li class="nav-item"><a class="nav-link<?= $tab === 'reconcile' ? ' active' : '' ?>" href="<?= e(url('admin/wallet-requests.php', ['tab' => 'reconcile'])) ?>">Ledger reconciliation</a></li></ul>
<?php if ($tab === 'reconcile'): $rec = WalletService::reconciliation(); $bad = array_filter($rec, static fn ($r) => (int) $r['mismatch'] === 1); ?>
  <div class="alert alert-<?= $bad ? 'danger' : 'success' ?>"><?= $bad ? count($bad) . ' account(s) have a cached balance that differs from the ledger.' : 'All cached wallet balances match the append-only ledger.' ?></div>
  <div class="table-responsive"><table class="table table-sm bg-white"><thead><tr><th>User</th><th class="text-end">Cached balance</th><th class="text-end">Ledger (credits − debits)</th><th class="text-end">Entries</th><th></th></tr></thead><tbody>
    <?php foreach ($rec as $r): ?><tr class="<?= (int) $r['mismatch'] ? 'table-danger' : '' ?>"><td><a href="<?= e(url('admin/users.php', ['id' => $r['id']])) ?>"><?= e($r['name'] ?: $r['phone']) ?></a></td><td class="text-end"><?= e(inr($r['wallet_balance'])) ?></td><td class="text-end"><?= e(inr(number_format((float) $r['ledger_balance'], 2, '.', ''))) ?></td><td class="text-end"><?= (int) $r['entries'] ?></td><td><?= (int) $r['mismatch'] ? 'Mismatch' : 'OK' ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
<?php else: ?>
  <div class="btn-group btn-group-sm mb-3" role="group" aria-label="Status filter"><?php foreach (['pending', 'approved', 'rejected', 'all'] as $s): ?><a class="btn btn-outline-secondary<?= $status === $s ? ' active' : '' ?>" href="<?= e(url('admin/wallet-requests.php', ['status' => $s])) ?>"><?= ucfirst($s) ?></a><?php endforeach; ?></div>
  <div class="table-responsive"><table class="table table-sm bg-white align-middle"><thead><tr><th>#</th><th>Customer</th><th class="text-end">Amount</th><th>Reference</th><th>Submitted</th><th>Proof</th><th>Status</th><th>Action</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?>
    <tr><td><?= (int) $r['id'] ?></td><td><a href="<?= e(url('admin/users.php', ['id' => $r['user_id']])) ?>"><?= e($r['name'] ?: $r['phone']) ?></a></td><td class="text-end"><?= e(inr($r['amount'])) ?></td><td><?= e($r['reference_note'] ?? '') ?></td><td class="small"><?= e(Time::display($r['created_at'])) ?></td>
      <td><a href="<?= e(url('admin/proof.php', ['type' => 'wallet', 'id' => $r['id']])) ?>">Download</a></td><td><?= e($r['status']) ?><?= $r['admin_notes'] ? '<div class="small text-muted">' . e($r['admin_notes']) . '</div>' : '' ?></td>
      <td><?php if ($r['status'] === 'pending'): ?>
        <form method="post" class="d-flex gap-1"><?= Csrf::field() ?><input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
          <input class="form-control form-control-sm" name="admin_notes" placeholder="Note / reason" aria-label="Note">
          <button class="btn btn-success btn-sm" name="action" value="approve" data-confirm="Approve and credit <?= e(inr($r['amount'])) ?> to this wallet?">Approve</button>
          <button class="btn btn-outline-danger btn-sm" name="action" value="reject" data-confirm="Reject this request? A reason is required.">Reject</button>
        </form>
      <?php endif; ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="8" class="text-center text-muted py-4">No requests.</td></tr><?php endif; ?>
  </tbody></table></div>
  <?= AdminPage::pager($total, $page, $size, ['status' => $status]) ?>
<?php endif; ?>
<?php AdminPage::footer();
