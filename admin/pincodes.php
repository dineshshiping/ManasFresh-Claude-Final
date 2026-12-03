<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\AuditLogger;
use ManasFresh\Services\ShippingService;

$admin = AdminPage::start();
$editId = AdminPage::intParam('id', false);
if (AdminPage::isPost()) {
    $action = (string) AdminPage::post('action', 'save');
    AdminPage::handle(static function () use ($action, $editId, $admin): void {
        if ($action === 'bulk') {
            $lines = preg_split('/\R/', trim((string) AdminPage::post('bulk'))) ?: [];
            if (count($lines) > 2000) {
                throw ApiException::validation(['bulk' => 'Import at most 2000 lines at a time.']);
            }
            $ok = 0;
            Database::transaction(static function () use ($lines, &$ok): void {
                foreach ($lines as $n => $line) {
                    if (trim($line) === '') {
                        continue;
                    }
                    $p = array_map('trim', explode(',', $line));
                    $existing = Database::value('SELECT id FROM pincodes WHERE pincode = ?', [$p[0] ?? '']);
                    try {
                        ShippingService::savePincode($existing !== null ? (int) $existing : null, [
                            'pincode' => $p[0] ?? '', 'zone_id' => $p[1] ?? '', 'is_cod_available' => $p[2] ?? '0', 'city' => $p[3] ?? '', 'state' => $p[4] ?? '', 'status' => 'active',
                        ]);
                    } catch (ApiException $e) {
                        throw ApiException::validation(['bulk' => 'Line ' . ($n + 1) . ': ' . implode(' ', $e->fieldErrors ?: [$e->getMessage()])]);
                    }
                    $ok++;
                }
            });
            AuditLogger::log($admin, 'shipping.pincodes_imported', 'pincode', null, null, ['count' => $ok]);
            return;
        }
        if ($action === 'delete') {
            $b = Database::one('SELECT * FROM pincodes WHERE id = ?', [$editId]);
            if ($b === null) {
                throw ApiException::notFound();
            }
            Database::exec('DELETE FROM pincodes WHERE id = ?', [$editId]);
            AuditLogger::log($admin, 'shipping.pincode_deleted', 'pincode', $editId, $b, null);
            return;
        }
        [$b, $a] = ShippingService::savePincode($editId, $_POST + ['is_cod_available' => '0']);
        AuditLogger::log($admin, $editId ? 'shipping.pincode_updated' : 'shipping.pincode_created', 'pincode', $a['id'], $b, $a);
    }, 'Pincodes updated.', 'admin/pincodes.php');
}
[$page, $size] = AdminPage::page(50);
$q = is_string($_GET['q'] ?? null) ? preg_replace('/\D/', '', $_GET['q']) : '';
$where = $q !== '' ? 'WHERE p.pincode LIKE ?' : '';
$params = $q !== '' ? [$q . '%'] : [];
$total = (int) Database::value("SELECT COUNT(*) FROM pincodes p $where", $params);
$rows = Database::all("SELECT p.*, z.zone_name FROM pincodes p LEFT JOIN shipping_zones z ON z.id = p.zone_id $where ORDER BY p.pincode LIMIT ? OFFSET ?", [...$params, $size, ($page - 1) * $size]);
$zones = Database::all('SELECT id, zone_name, is_fallback FROM shipping_zones ORDER BY id');
$edit = $editId ? Database::one('SELECT * FROM pincodes WHERE id = ?', [$editId]) : null;
$v = static fn (string $f, $d = '') => AdminPage::old($f, $edit[$f] ?? $d);
AdminPage::header('Pincodes', 'pincodes');
?>
<h1 class="h3 mb-3">Pincodes</h1>
<div class="row g-4">
  <div class="col-lg-7">
    <form class="d-flex gap-2 mb-2" method="get"><label class="visually-hidden" for="q">Search</label><input class="form-control form-control-sm" id="q" name="q" placeholder="Pincode starts with…" value="<?= e($q) ?>"><button class="btn btn-sm btn-primary">Search</button></form>
    <div class="table-responsive"><table class="table table-sm bg-white"><thead><tr><th>Pincode</th><th>Zone</th><th>City</th><th>State</th><th>COD</th><th>Status</th><th></th></tr></thead><tbody>
      <?php foreach ($rows as $p): ?><tr><td class="mono"><?= e($p['pincode']) ?></td><td><?= e($p['zone_name'] ?? '— (fallback)') ?></td><td><?= e($p['city']) ?></td><td><?= e($p['state']) ?></td><td><?= (int) $p['is_cod_available'] ? 'Yes' : 'No' ?></td><td><?= e($p['status']) ?></td><td><a class="btn btn-outline-primary btn-sm" href="<?= e(url('admin/pincodes.php', ['id' => $p['id']])) ?>">Edit</a></td></tr><?php endforeach; ?>
      <?php if (!$rows): ?><tr><td colspan="7" class="text-muted text-center py-3">No pincodes mapped. Unmapped pincodes use the fallback zone (prepaid only).</td></tr><?php endif; ?>
    </tbody></table></div>
    <?= AdminPage::pager($total, $page, $size, $q !== '' ? ['q' => $q] : []) ?>
  </div>
  <div class="col-lg-5">
    <form method="post" class="card card-body mb-3" novalidate><?= Csrf::field() ?>
      <h2 class="h6"><?= $edit ? 'Edit pincode' : 'Add pincode' ?></h2>
      <div class="row g-2">
        <div class="col-6"><label class="form-label small" for="pc">Pincode</label><input class="form-control form-control-sm<?= AdminPage::invalid('pincode') ?>" id="pc" name="pincode" maxlength="6" value="<?= e($v('pincode')) ?>"><?= AdminPage::fieldError('pincode') ?></div>
        <div class="col-6"><label class="form-label small" for="pz">Zone</label><select class="form-select form-select-sm<?= AdminPage::invalid('zone_id') ?>" id="pz" name="zone_id"><option value="">None</option><?php foreach ($zones as $z): ?><option value="<?= (int) $z['id'] ?>"<?= (string) $v('zone_id') === (string) $z['id'] ? ' selected' : '' ?>><?= e($z['zone_name']) ?></option><?php endforeach; ?></select><?= AdminPage::fieldError('zone_id') ?></div>
        <div class="col-6"><label class="form-label small" for="pcity">City</label><input class="form-control form-control-sm" id="pcity" name="city" value="<?= e($v('city')) ?>"></div>
        <div class="col-6"><label class="form-label small" for="pst">State</label><input class="form-control form-control-sm" id="pst" name="state" value="<?= e($v('state')) ?>"></div>
        <div class="col-6 form-check ms-2"><input class="form-check-input<?= AdminPage::invalid('is_cod_available') ?>" type="checkbox" id="pcod" name="is_cod_available" value="1"<?= $v('is_cod_available', '0') === '1' ? ' checked' : '' ?>><label class="form-check-label small" for="pcod">COD available</label><?= AdminPage::fieldError('is_cod_available') ?></div>
        <div class="col-5"><label class="visually-hidden" for="pstat">Status</label><select class="form-select form-select-sm" id="pstat" name="status"><?php foreach (['active', 'inactive'] as $s): ?><option<?= $v('status', 'active') === $s ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="d-flex gap-2 mt-2"><button class="btn btn-success btn-sm" name="action" value="save">Save</button><?php if ($edit): ?><a class="btn btn-outline-secondary btn-sm" href="<?= e(url('admin/pincodes.php')) ?>">New</a><button class="btn btn-outline-danger btn-sm ms-auto" name="action" value="delete" data-confirm="Delete this pincode mapping?">Delete</button><?php endif; ?></div>
    </form>
    <form method="post" class="card card-body"><?= Csrf::field() ?><input type="hidden" name="action" value="bulk">
      <h2 class="h6">Bulk import / update</h2>
      <label class="form-label small" for="bulk">One per line: <code>pincode,zone_id,cod(0/1),city,state</code></label>
      <textarea class="form-control form-control-sm mono<?= AdminPage::invalid('bulk') ?>" id="bulk" name="bulk" rows="5"><?= e(AdminPage::old('bulk')) ?></textarea><?= AdminPage::fieldError('bulk') ?>
      <button class="btn btn-primary btn-sm mt-2">Import</button>
    </form>
  </div>
</div>
<?php AdminPage::footer();
