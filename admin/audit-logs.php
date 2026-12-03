<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Database;
use ManasFresh\Core\Time;
use ManasFresh\Http\AdminPage;

AdminPage::start();
[$page, $size] = AdminPage::page(50);
$action = is_string($_GET['action'] ?? null) ? preg_replace('/[^a-z_.]/', '', $_GET['action']) : '';
$resource = is_string($_GET['resource_type'] ?? null) ? preg_replace('/[^a-z_]/', '', $_GET['resource_type']) : '';
$where = ['1=1'];
$params = [];
if ($action !== '') {
    $where[] = 'action LIKE ?';
    $params[] = $action . '%';
}
if ($resource !== '') {
    $where[] = 'resource_type = ?';
    $params[] = $resource;
}
$w = implode(' AND ', $where);
$total = (int) Database::value("SELECT COUNT(*) FROM admin_audit_logs WHERE $w", $params);
$rows = Database::all("SELECT * FROM admin_audit_logs WHERE $w ORDER BY id DESC LIMIT ? OFFSET ?", [...$params, $size, ($page - 1) * $size]);
AdminPage::header('Audit log', 'audit');
?>
<h1 class="h3 mb-3">Audit log</h1>
<form class="row g-2 mb-3" method="get">
  <div class="col-md-3"><label class="visually-hidden" for="a">Action</label><input class="form-control form-control-sm" id="a" name="action" placeholder="Action prefix, e.g. payment." value="<?= e($action) ?>"></div>
  <div class="col-md-3"><label class="visually-hidden" for="r">Resource</label><input class="form-control form-control-sm" id="r" name="resource_type" placeholder="Resource type, e.g. order" value="<?= e($resource) ?>"></div>
  <div class="col-md-2"><button class="btn btn-primary btn-sm">Filter</button></div>
</form>
<div class="table-responsive"><table class="table table-sm bg-white small"><thead><tr><th>When</th><th>Admin</th><th>Action</th><th>Resource</th><th>Before</th><th>After</th><th>IP</th><th>Request</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?>
  <tr><td class="text-nowrap"><?= e(Time::display($r['created_at'])) ?></td><td><?= e($r['admin_name'] ?? '—') ?></td><td class="mono"><?= e($r['action']) ?></td><td><?= e($r['resource_type']) ?> <?= e($r['resource_id'] ?? '') ?></td>
    <td class="mono text-break"><?= e(mb_substr((string) $r['before_data'], 0, 300)) ?></td><td class="mono text-break"><?= e(mb_substr((string) $r['after_data'], 0, 300)) ?></td><td><?= e($r['ip_address']) ?></td><td class="mono"><?= e(substr((string) $r['request_id'], 0, 8)) ?></td></tr>
<?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="8" class="text-center text-muted py-4">No entries.</td></tr><?php endif; ?>
</tbody></table></div>
<?= AdminPage::pager($total, $page, $size, array_filter(['action' => $action, 'resource_type' => $resource])) ?>
<?php AdminPage::footer();
