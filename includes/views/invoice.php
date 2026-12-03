<?php
/** @var array $order @var array $items @var array $address @var array $buyer @var array $hsn_summary @var string $document_type @var array $seller @var string $issued_at */
use ManasFresh\Core\Money;
$paise = static fn ($v) => Money::toPaise($v);
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($document_type) ?> <?= e($order['invoice_number']) ?></title>
<link rel="stylesheet" href="<?= e(asset('vendor/bootstrap/css/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/invoice.css')) ?>">
</head>
<body>
<main class="invoice container my-4">
  <div class="d-flex justify-content-between align-items-start mb-4 no-print">
    <button type="button" class="btn btn-outline-secondary btn-sm" data-back>Back</button>
    <button type="button" class="btn btn-success btn-sm" data-print>Print / Save as PDF</button>
  </div>
  <header class="d-flex justify-content-between flex-wrap gap-3 border-bottom pb-3 mb-3">
    <div>
      <h1 class="h4 mb-1"><?= e($document_type) ?></h1>
      <div class="small">No. <strong><?= e($order['invoice_number']) ?></strong></div>
      <div class="small">Date: <?= e($issued_at) ?></div>
      <div class="small">Order: <?= e($order['order_number']) ?></div>
    </div>
    <div class="text-md-end small">
      <div class="fw-bold"><?= e($seller['legal_name']) ?></div>
      <?php if ($seller['address']): ?><div><?= e($seller['address']) ?></div><?php endif; ?>
      <?php if ($seller['state']): ?><div>State: <?= e($seller['state']) ?></div><?php endif; ?>
      <?php if ($seller['gstin']): ?><div>GSTIN: <strong><?= e($seller['gstin']) ?></strong></div><?php endif; ?>
      <?php if ($seller['email']): ?><div><?= e($seller['email']) ?></div><?php endif; ?>
    </div>
  </header>
  <section class="row small mb-3">
    <div class="col-sm-6">
      <h2 class="h6">Bill / Ship to</h2>
      <div><?= e($address['name'] ?? '') ?> · <?= e($address['phone'] ?? '') ?></div>
      <div><?= e($address['address_line1'] ?? '') ?><?= !empty($address['address_line2']) ? ', ' . e($address['address_line2']) : '' ?></div>
      <div><?= e($address['city'] ?? '') ?>, <?= e($address['state'] ?? '') ?> — <?= e($address['pincode'] ?? '') ?></div>
    </div>
    <div class="col-sm-6 text-sm-end">
      <div>Place of supply: <strong><?= e($order['place_of_supply'] ?? '') ?></strong></div>
      <div>Payment: <?= e(strtoupper(str_replace('_', ' ', $order['payment_method']))) ?> (<?= e($order['payment_status']) ?>)</div>
    </div>
  </section>
  <table class="table table-sm table-bordered small align-middle">
    <thead class="table-light"><tr><th>#</th><th>Item</th><th>HSN</th><th class="text-end">Qty</th><th class="text-end">Unit (incl. GST)</th><th class="text-end">Taxable</th><th class="text-end">GST %</th><?php if ($paise($order['igst_amount']) > 0): ?><th class="text-end">IGST</th><?php else: ?><th class="text-end">CGST</th><th class="text-end">SGST</th><?php endif; ?><th class="text-end">Total</th></tr></thead>
    <tbody>
    <?php foreach ($items as $n => $i): ?>
      <tr>
        <td><?= $n + 1 ?></td><td><?= e($i['product_name']) ?><br><span class="text-muted">SKU <?= e($i['product_sku']) ?></span></td><td><?= e($i['product_hsn_code'] ?: '—') ?></td>
        <td class="text-end"><?= (int) $i['quantity'] ?></td><td class="text-end"><?= e(inr($i['unit_price'])) ?></td><td class="text-end"><?= e(inr($i['taxable_amount'])) ?></td><td class="text-end"><?= e($i['gst_percent']) ?></td>
        <?php if ($paise($order['igst_amount']) > 0): ?><td class="text-end"><?= e(inr($i['igst_amount'])) ?></td><?php else: ?><td class="text-end"><?= e(inr($i['cgst_amount'])) ?></td><td class="text-end"><?= e(inr($i['sgst_amount'])) ?></td><?php endif; ?>
        <td class="text-end"><?= e(inr($i['total'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="row">
    <div class="col-md-7">
      <h2 class="h6">Tax summary</h2>
      <table class="table table-sm small"><thead><tr><th>HSN</th><th>Rate</th><th class="text-end">Taxable</th><th class="text-end">CGST</th><th class="text-end">SGST</th><th class="text-end">IGST</th></tr></thead><tbody>
      <?php foreach ($hsn_summary as $s): ?><tr><td><?= e($s['hsn']) ?></td><td><?= e($s['rate']) ?>%</td><td class="text-end"><?= e(inr($s['taxable'])) ?></td><td class="text-end"><?= e(inr($s['cgst'])) ?></td><td class="text-end"><?= e(inr($s['sgst'])) ?></td><td class="text-end"><?= e(inr($s['igst'])) ?></td></tr><?php endforeach; ?>
      </tbody></table>
    </div>
    <div class="col-md-5">
      <table class="table table-sm small">
        <tr><th>Taxable value</th><td class="text-end"><?= e(inr($order['taxable_amount'])) ?></td></tr>
        <?php if ($paise($order['igst_amount']) > 0): ?><tr><th>IGST</th><td class="text-end"><?= e(inr($order['igst_amount'])) ?></td></tr>
        <?php else: ?><tr><th>CGST</th><td class="text-end"><?= e(inr($order['cgst_amount'])) ?></td></tr><tr><th>SGST</th><td class="text-end"><?= e(inr($order['sgst_amount'])) ?></td></tr><?php endif; ?>
        <tr><th>Items total (incl. GST)</th><td class="text-end"><?= e(inr($order['subtotal'])) ?></td></tr>
        <tr><th>Shipping (non-taxable)</th><td class="text-end"><?= e(inr($order['shipping_cost'])) ?></td></tr>
        <tr><th>Discount</th><td class="text-end"><?= e(inr($order['discount_amount'])) ?></td></tr>
        <tr class="fs-6"><th>Amount payable</th><td class="text-end fw-bold"><?= e(inr($order['final_amount'])) ?></td></tr>
      </table>
    </div>
  </div>
  <footer class="small text-muted border-top pt-2">
    <?= $document_type === 'Tax Invoice' ? 'This is a computer-generated tax invoice.' : 'This is a computer-generated order receipt. The seller is not GST-registered; this is not a tax invoice.' ?>
    Times shown in <?= e($timezone) ?>.
  </footer>
</main>
<script src="<?= e(asset('js/invoice.js')) ?>"></script>
</body>
</html>
