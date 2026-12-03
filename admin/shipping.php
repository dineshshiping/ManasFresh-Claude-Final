<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Settings;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\AuditLogger;
use ManasFresh\Services\ShippingService;

$admin = AdminPage::start();
if (AdminPage::isPost()) {
    $action = (string) AdminPage::post('action');
    AdminPage::handle(static function () use ($action, $admin): void {
        switch ($action) {
            case 'zone':
                $id = AdminPage::intParam('zone_id', false);
                [$b, $a] = ShippingService::saveZone($id, $_POST);
                AuditLogger::log($admin, $id ? 'shipping.zone_updated' : 'shipping.zone_created', 'shipping_zone', $a['id'], $b, $a);
                break;
            case 'fallback':
                $id = (int) AdminPage::intParam('zone_id');
                $before = Database::value('SELECT id FROM shipping_zones WHERE is_fallback = 1 LIMIT 1');
                ShippingService::setFallback($id);
                AuditLogger::log($admin, 'shipping.fallback_changed', 'shipping_zone', $id, ['fallback_zone_id' => $before], ['fallback_zone_id' => $id]);
                break;
            case 'rate':
                $id = AdminPage::intParam('rate_id', false);
                [$b, $a] = ShippingService::saveRate($id, $_POST);
                AuditLogger::log($admin, $id ? 'shipping.rate_updated' : 'shipping.rate_created', 'shipping_rate', $a['id'], $b, $a);
                break;
            case 'rate_delete':
                $id = (int) AdminPage::intParam('rate_id');
                $b = Database::one('SELECT * FROM shipping_rates WHERE id = ?', [$id]);
                if ($b === null) {
                    throw ApiException::notFound();
                }
                Database::exec('DELETE FROM shipping_rates WHERE id = ?', [$id]);
                AuditLogger::log($admin, 'shipping.rate_deleted', 'shipping_rate', $id, $b, null);
                break;
            case 'calc':
                $divisor = AdminPage::post('volumetric_divisor');
                $mode = AdminPage::post('weight_rounding_mode');
                if (!is_string($divisor) || !ctype_digit($divisor) || (int) $divisor < 1000 || (int) $divisor > 10000) {
                    throw ApiException::validation(['volumetric_divisor' => 'Use a divisor between 1000 and 10000 (5000 is standard).']);
                }
                if (!isset(ShippingService::ROUNDING_MODES[$mode])) {
                    throw ApiException::validation(['weight_rounding_mode' => 'Choose a rounding mode.']);
                }
                $before = ['volumetric_divisor' => Settings::get('volumetric_divisor'), 'weight_rounding_mode' => Settings::get('weight_rounding_mode')];
                Settings::set('volumetric_divisor', $divisor);
                Settings::set('weight_rounding_mode', $mode);
                AuditLogger::log($admin, 'settings.updated', 'settings', 'shipping', $before, ['volumetric_divisor' => $divisor, 'weight_rounding_mode' => $mode]);
                break;
            default:
                throw ApiException::validation([], 'Unknown action.');
        }
    }, 'Shipping updated.', 'admin/shipping.php');
}
$zones = Database::all('SELECT z.*, (SELECT COUNT(*) FROM pincodes p WHERE p.zone_id = z.id) AS pincodes FROM shipping_zones z ORDER BY z.id');
$rates = Database::all('SELECT * FROM shipping_rates ORDER BY zone_id, slab_kg');
$byZone = [];
foreach ($rates as $r) {
    $byZone[(int) $r['zone_id']][] = $r;
}
$rateCols = ['slab_kg' => 'Slab kg', 'prepaid_rate' => 'Prepaid', 'cod_rate' => 'COD', 'prepaid_extra_per_kg' => 'Prepaid +/kg', 'cod_extra_per_kg' => 'COD +/kg', 'cod_handling_fee' => 'COD fee', 'minimum_shipping_charge' => 'Minimum'];
AdminPage::header('Shipping', 'shipping');
?>
<h1 class="h3 mb-3">Shipping zones &amp; rates</h1>
<p class="small text-muted">Chargeable weight = max(actual, volumetric) rounded up. The smallest active slab ≥ chargeable weight is used; above the largest slab, each extra kg (rounded up) is charged. COD adds the COD handling fee once. Final = max(base + extra + COD fee, minimum). Unknown pincodes use the single fallback zone for prepaid orders only.</p>
<form method="post" class="card card-body mb-4"><?= Csrf::field() ?><input type="hidden" name="action" value="calc">
  <div class="row g-2 align-items-end">
    <div class="col-md-3"><label class="form-label small" for="vd">Volumetric divisor</label><input class="form-control form-control-sm<?= AdminPage::invalid('volumetric_divisor') ?>" id="vd" name="volumetric_divisor" value="<?= e(Settings::get('volumetric_divisor', '5000')) ?>"><?= AdminPage::fieldError('volumetric_divisor') ?></div>
    <div class="col-md-3"><label class="form-label small" for="wr">Weight rounding</label><select class="form-select form-select-sm" id="wr" name="weight_rounding_mode"><?php foreach (['next_0_5kg' => 'Next 0.5 kg', 'next_1kg' => 'Next 1 kg', 'next_0_1kg' => 'Next 0.1 kg'] as $k => $l): ?><option value="<?= $k ?>"<?= Settings::get('weight_rounding_mode') === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><button class="btn btn-primary btn-sm">Save</button></div>
  </div>
</form>
<?php foreach ($zones as $z): ?>
<section class="card mb-4"><div class="card-body">
  <form method="post" class="row g-2 align-items-end mb-3"><?= Csrf::field() ?><input type="hidden" name="action" value="zone"><input type="hidden" name="zone_id" value="<?= (int) $z['id'] ?>">
    <div class="col-md-3"><label class="form-label small" for="zn<?= (int) $z['id'] ?>">Zone</label><input class="form-control form-control-sm" id="zn<?= (int) $z['id'] ?>" name="zone_name" value="<?= e($z['zone_name']) ?>"></div>
    <div class="col-md-2"><label class="form-label small" for="zc<?= (int) $z['id'] ?>">Courier</label><input class="form-control form-control-sm" id="zc<?= (int) $z['id'] ?>" name="courier_name" value="<?= e($z['courier_name']) ?>"></div>
    <div class="col-md-2"><label class="form-label small" for="zd<?= (int) $z['id'] ?>">Delivery estimate</label><input class="form-control form-control-sm" id="zd<?= (int) $z['id'] ?>" name="estimated_delivery_days" value="<?= e($z['estimated_delivery_days']) ?>"></div>
    <div class="col-md-2"><label class="form-label small" for="zs<?= (int) $z['id'] ?>">Status</label><select class="form-select form-select-sm" id="zs<?= (int) $z['id'] ?>" name="status"><?php foreach (['active', 'inactive'] as $s): ?><option<?= $z['status'] === $s ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
    <div class="col-md-3 d-flex gap-2"><button class="btn btn-outline-primary btn-sm">Save zone</button>
      <?php if ((int) $z['is_fallback'] === 1): ?><span class="badge text-bg-info align-self-center">Fallback zone</span><?php else: ?><button class="btn btn-outline-secondary btn-sm" name="action" value="fallback" data-confirm="Make this the fallback zone for unmapped pincodes (prepaid only)?">Make fallback</button><?php endif; ?></div>
    <div class="col-12 small text-muted"><?= (int) $z['pincodes'] ?> mapped pincode(s)</div>
  </form>
  <div class="table-responsive"><table class="table table-sm rates-table mb-0"><thead><tr><?php foreach ($rateCols as $l): ?><th><?= e($l) ?></th><?php endforeach; ?><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach (($byZone[(int) $z['id']] ?? []) as $r): ?>
    <tr><td colspan="<?= count($rateCols) + 2 ?>" class="p-0">
      <form method="post" class="d-flex flex-wrap gap-1 align-items-center p-1"><?= Csrf::field() ?><input type="hidden" name="action" value="rate"><input type="hidden" name="rate_id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="zone_id" value="<?= (int) $z['id'] ?>">
        <?php foreach ($rateCols as $c => $l): ?><input class="form-control form-control-sm" name="<?= $c ?>" value="<?= e($r[$c]) ?>" aria-label="<?= e($l) ?>"><?php endforeach; ?>
        <select class="form-select form-select-sm w-auto" name="status" aria-label="Status"><?php foreach (['active', 'inactive'] as $s): ?><option<?= $r['status'] === $s ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select>
        <button class="btn btn-outline-primary btn-sm">Save</button>
        <button class="btn btn-outline-danger btn-sm" name="action" value="rate_delete" data-confirm="Delete this rate slab?">Delete</button>
      </form>
    </td></tr>
    <?php endforeach; ?>
    <tr><td colspan="<?= count($rateCols) + 2 ?>" class="p-0">
      <form method="post" class="d-flex flex-wrap gap-1 align-items-center p-1 bg-light"><?= Csrf::field() ?><input type="hidden" name="action" value="rate"><input type="hidden" name="zone_id" value="<?= (int) $z['id'] ?>">
        <?php foreach ($rateCols as $c => $l): ?><input class="form-control form-control-sm" name="<?= $c ?>" placeholder="<?= e($l) ?>" aria-label="New <?= e($l) ?>"><?php endforeach; ?>
        <input type="hidden" name="status" value="active"><button class="btn btn-success btn-sm">Add slab</button>
      </form>
    </td></tr>
  </tbody></table></div>
</div></section>
<?php endforeach; ?>
<form method="post" class="card card-body"><?= Csrf::field() ?><input type="hidden" name="action" value="zone"><input type="hidden" name="status" value="active">
  <h2 class="h6">New zone</h2>
  <div class="row g-2"><div class="col-md-4"><input class="form-control form-control-sm<?= AdminPage::invalid('zone_name') ?>" name="zone_name" placeholder="Zone name" aria-label="Zone name"><?= AdminPage::fieldError('zone_name') ?></div><div class="col-md-3"><input class="form-control form-control-sm" name="courier_name" placeholder="Courier" aria-label="Courier"></div><div class="col-md-3"><input class="form-control form-control-sm" name="estimated_delivery_days" placeholder="e.g. 3-5 days" aria-label="Delivery estimate"></div><div class="col-md-2"><button class="btn btn-success btn-sm">Create</button></div></div>
</form>
<?php AdminPage::footer();
