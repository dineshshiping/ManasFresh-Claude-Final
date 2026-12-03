<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Time;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\AuditLogger;
use ManasFresh\Services\OrderService;

$admin = AdminPage::start();
$id = (int) AdminPage::intParam('id');
$self = 'admin/order.php?id=' . $id;
$pick = static fn (array $o) => array_intersect_key($o, array_flip(['order_status', 'payment_status', 'shipping_cost', 'final_amount', 'courier_name', 'tracking_number', 'invoice_number', 'admin_notes']));

if (AdminPage::isPost()) {
    $action = (string) AdminPage::post('action');
    AdminPage::handle(static function () use ($action, $id, $admin, $pick): void {
        switch ($action) {
            case 'transition':
                $to = (string) AdminPage::post('to');
                [$b, $a] = OrderService::transition($id, (string) AdminPage::post('expected'), $to, $admin, [
                    'courier_name' => AdminPage::post('courier_name'), 'tracking_number' => AdminPage::post('tracking_number'), 'reason' => AdminPage::post('reason'),
                ]);
                AuditLogger::log($admin, 'order.status_changed', 'order', $id, $pick($b), $pick($a));
                break;
            case 'confirm_payment':
                $manual = AdminPage::post('manual_override') === '1';
                [$b, $a] = OrderService::confirmPayment($id, $admin, AdminPage::post('note') ?: null, $manual);
                AuditLogger::log($admin, $manual ? 'payment.manual_override' : 'payment.confirmed', 'order', $id, $pick($b), $pick($a) + ['note' => AdminPage::post('note')]);
                break;
            case 'reject_payment':
                [$b, $a] = OrderService::rejectPayment($id, $admin, (string) AdminPage::post('note'));
                AuditLogger::log($admin, 'payment.proof_rejected', 'order', $id, $pick($b), $pick($a));
                break;
            case 'shipping_override':
                [$b, $a] = OrderService::overrideShipping($id, (string) AdminPage::post('shipping_cost'), (string) AdminPage::post('reason'), $admin);
                AuditLogger::log($admin, 'shipping.manual_override', 'order', $id, $pick($b), $pick($a) + ['reason' => AdminPage::post('reason')]);
                break;
            case 'notes':
                $before = Database::one('SELECT admin_notes FROM orders WHERE id = ?', [$id]);
                $notes = mb_substr((string) AdminPage::post('admin_notes'), 0, 5000);
                Database::exec('UPDATE orders SET admin_notes = ? WHERE id = ?', [$notes, $id]);
                AuditLogger::log($admin, 'order.notes_updated', 'order', $id, $before, ['admin_notes' => $notes]);
                break;
            default:
                throw ApiException::validation([], 'Unknown action.');
        }
    }, 'Order updated.', $self);
}

$o = Database::one('SELECT o.*, u.name AS customer_name, u.phone AS customer_phone, u.email AS customer_email FROM orders o JOIN users u ON u.id = o.user_id WHERE o.id = ?', [$id]);
if ($o === null) {
    http_response_code(404);
    exit('Order not found.');
}
$items = Database::all('SELECT * FROM order_items WHERE order_id = ? ORDER BY id', [$id]);
$logs = Database::all('SELECT * FROM order_status_logs WHERE order_id = ? ORDER BY id', [$id]);
$addr = json_decode((string) $o['shipping_address'], true) ?: [];
$next = OrderService::TRANSITIONS[$o['order_status']] ?? [];
AdminPage::header('Order ' . $o['order_number'], 'orders');
?>
<a class="small" href="<?= e(url('admin/orders.php')) ?>">← Orders</a>
<div class="d-flex flex-wrap justify-content-between align-items-center my-3 gap-2">
  <h1 class="h3 mb-0">Order <?= e($o['order_number']) ?></h1>
  <div class="d-flex gap-2"><span class="badge text-bg-primary fs-6"><?= e($o['order_status']) ?></span><span class="badge text-bg-secondary fs-6"><?= e($o['payment_method']) ?> · <?= e($o['payment_status']) ?></span>
    <?php if ($o['invoice_number']): ?><a class="btn btn-outline-secondary btn-sm" target="_blank" rel="noopener" href="<?= e(url('admin/invoice.php', ['id' => $id])) ?>"><?= $o['seller_gstin'] ? 'Tax invoice' : 'Order receipt' ?></a><?php endif; ?></div>
</div>
<div class="row g-4">
  <div class="col-xl-8">
    <div class="card card-body mb-3">
      <div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Item</th><th>HSN</th><th class="text-end">Qty</th><th class="text-end">Unit</th><th class="text-end">GST%</th><th class="text-end">Taxable</th><th class="text-end">Tax</th><th class="text-end">Total</th></tr></thead><tbody>
        <?php foreach ($items as $i): ?><tr><td><?= e($i['product_name']) ?><div class="small text-muted mono"><?= e($i['product_sku']) ?></div></td><td><?= e($i['product_hsn_code'] ?: '—') ?></td><td class="text-end"><?= (int) $i['quantity'] ?></td><td class="text-end"><?= e(inr($i['unit_price'])) ?></td><td class="text-end"><?= e($i['gst_percent']) ?></td><td class="text-end"><?= e(inr($i['taxable_amount'])) ?></td><td class="text-end"><?= e(inr($i['tax_amount'])) ?></td><td class="text-end"><?= e(inr($i['total'])) ?></td></tr><?php endforeach; ?>
      </tbody><tfoot class="small">
        <tr><th colspan="7" class="text-end">Subtotal (incl. GST)</th><td class="text-end"><?= e(inr($o['subtotal'])) ?></td></tr>
        <tr><th colspan="7" class="text-end">Taxable / CGST / SGST / IGST</th><td class="text-end"><?= e(inr($o['taxable_amount'])) ?> / <?= e(inr($o['cgst_amount'])) ?> / <?= e(inr($o['sgst_amount'])) ?> / <?= e(inr($o['igst_amount'])) ?></td></tr>
        <tr><th colspan="7" class="text-end">Shipping<?= (int) $o['is_shipping_overridden'] ? ' (overridden)' : '' ?> · <?= e($o['shipping_zone_name']) ?> · <?= e($o['chargeable_weight_kg']) ?> kg chargeable</th><td class="text-end"><?= e(inr($o['shipping_cost'])) ?></td></tr>
        <tr><th colspan="7" class="text-end fs-6">Final amount</th><td class="text-end fw-bold fs-6"><?= e(inr($o['final_amount'])) ?></td></tr>
      </tfoot></table></div>
    </div>
    <div class="card card-body mb-3"><h2 class="h6">History</h2>
      <table class="table table-sm small mb-0"><thead><tr><th>When</th><th>Type</th><th>From → To</th><th>By</th><th>Note</th></tr></thead><tbody>
        <?php foreach ($logs as $l): ?><tr><td><?= e(Time::display($l['created_at'])) ?></td><td><?= e($l['status_type']) ?></td><td><?= e($l['old_status'] ?? '—') ?> → <?= e($l['new_status']) ?></td><td><?= e($l['admin_name'] ?? 'system/customer') ?><?= (int) $l['is_manual_override'] ? ' <span class="badge text-bg-warning">override</span>' : '' ?></td><td><?= e($l['reason'] ?? '') ?></td></tr><?php endforeach; ?>
      </tbody></table>
    </div>
  </div>
  <div class="col-xl-4">
    <div class="card card-body mb-3 small">
      <h2 class="h6">Customer</h2>
      <div><a href="<?= e(url('admin/users.php', ['id' => $o['user_id']])) ?>"><?= e($o['customer_name'] ?: 'Customer') ?></a> · <?= e($o['customer_phone']) ?></div>
      <h2 class="h6 mt-3">Ship to</h2>
      <address class="mb-0"><?= e($addr['name'] ?? '') ?>, <?= e($addr['phone'] ?? '') ?><br><?= e($addr['address_line1'] ?? '') ?> <?= e($addr['address_line2'] ?? '') ?><br><?= e($addr['city'] ?? '') ?>, <?= e($addr['state'] ?? '') ?> — <?= e($addr['pincode'] ?? '') ?></address>
      <?php if ($o['notes']): ?><div class="mt-2">Customer note: <?= e($o['notes']) ?></div><?php endif; ?>
      <?php if ($o['tracking_number']): ?><div class="mt-2">Courier: <?= e($o['courier_name']) ?> · Tracking: <?= e($o['tracking_number']) ?></div><?php endif; ?>
    </div>

    <?php if (in_array($o['payment_method'], ['upi', 'bank_transfer'], true) && !in_array($o['payment_status'], ['paid', 'refunded'], true) && $o['order_status'] !== 'cancelled'): ?>
    <div class="card card-body mb-3">
      <h2 class="h6">Payment review</h2>
      <?php if ($o['payment_proof']): ?><p class="small mb-2">Proof uploaded <?= e(Time::display($o['proof_uploaded_at'])) ?><?= $o['bank_reference'] ? ' · Ref ' . e($o['bank_reference']) : '' ?> — <a href="<?= e(url('admin/proof.php', ['type' => 'order', 'id' => $id])) ?>">Download proof</a></p><?php else: ?><p class="small text-muted">No proof uploaded yet.</p><?php endif; ?>
      <form method="post"><?= Csrf::field() ?>
        <label class="form-label small" for="pnote">Note / reason</label>
        <input class="form-control form-control-sm mb-2<?= AdminPage::invalid('note') ?>" id="pnote" name="note" maxlength="500"><?= AdminPage::fieldError('note') ?>
        <?php if ($o['payment_status'] !== 'proof_uploaded'): ?><div class="form-check small mb-2"><input class="form-check-input" type="checkbox" name="manual_override" value="1" id="mo"><label class="form-check-label" for="mo">Manual override (payment verified without proof — reason required)</label></div><?php endif; ?>
        <div class="d-flex gap-2">
          <button class="btn btn-success btn-sm" name="action" value="confirm_payment" data-confirm="Mark this payment as received and confirm the order?">Confirm payment</button>
          <?php if ($o['payment_status'] === 'proof_uploaded'): ?><button class="btn btn-outline-danger btn-sm" name="action" value="reject_payment" data-confirm="Reject this proof? The customer can upload a new one.">Reject proof</button><?php endif; ?>
        </div>
      </form>
    </div>
    <?php endif; ?>

    <?php if ($next): ?>
    <div class="card card-body mb-3">
      <h2 class="h6">Change status</h2>
      <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="transition"><input type="hidden" name="expected" value="<?= e($o['order_status']) ?>">
        <label class="form-label small" for="to">Move to</label>
        <select class="form-select form-select-sm mb-2" id="to" name="to"><?php foreach ($next as $n): ?><option value="<?= e($n) ?>"><?= e($n) ?></option><?php endforeach; ?></select>
        <?php if (in_array('shipped', $next, true)): ?>
          <input class="form-control form-control-sm mb-2" name="courier_name" placeholder="Courier" value="<?= e($o['courier_name']) ?>" aria-label="Courier">
          <input class="form-control form-control-sm mb-2<?= AdminPage::invalid('tracking_number') ?>" name="tracking_number" placeholder="Tracking number (required for shipped)" aria-label="Tracking number"><?= AdminPage::fieldError('tracking_number') ?>
        <?php endif; ?>
        <input class="form-control form-control-sm mb-2<?= AdminPage::invalid('reason') ?>" name="reason" placeholder="Reason / note (required for cancel)" maxlength="500" aria-label="Reason"><?= AdminPage::fieldError('reason') ?>
        <button class="btn btn-primary btn-sm" data-confirm="Apply this status change? Cancelling restores stock and refunds paid prepaid orders to the customer's wallet.">Apply</button>
      </form>
    </div>
    <?php endif; ?>

    <?php if ($o['payment_method'] !== 'wallet' && !in_array($o['payment_status'], ['paid', 'refunded'], true) && in_array($o['order_status'], ['pending', 'confirmed'], true)): ?>
    <form method="post" class="card card-body mb-3"><?= Csrf::field() ?><input type="hidden" name="action" value="shipping_override">
      <h2 class="h6">Shipping override</h2>
      <div class="input-group input-group-sm mb-2"><span class="input-group-text">₹</span><input class="form-control<?= AdminPage::invalid('shipping_cost') ?>" name="shipping_cost" value="<?= e($o['shipping_cost']) ?>" aria-label="Shipping cost"></div><?= AdminPage::fieldError('shipping_cost') ?>
      <input class="form-control form-control-sm mb-2<?= AdminPage::invalid('reason') ?>" name="reason" placeholder="Reason (audited)" aria-label="Override reason">
      <button class="btn btn-warning btn-sm" data-confirm="Override the shipping charge? This changes the payable amount and is audited.">Override</button>
    </form>
    <?php endif; ?>

    <form method="post" class="card card-body"><?= Csrf::field() ?><input type="hidden" name="action" value="notes">
      <label class="form-label h6" for="anotes">Admin notes (internal)</label>
      <textarea class="form-control form-control-sm mb-2" id="anotes" name="admin_notes" rows="3" maxlength="5000"><?= e($o['admin_notes']) ?></textarea>
      <button class="btn btn-outline-secondary btn-sm">Save notes</button>
    </form>
  </div>
</div>
<?php AdminPage::footer();
