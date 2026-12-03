<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Time;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\OrderService;

AdminPage::start();
[$page, $size] = AdminPage::page();
$f = [
    'q' => is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100) : '',
    'order_status' => is_string($_GET['order_status'] ?? null) ? $_GET['order_status'] : '',
    'payment_status' => is_string($_GET['payment_status'] ?? null) ? $_GET['payment_status'] : '',
    'payment_method' => is_string($_GET['payment_method'] ?? null) ? $_GET['payment_method'] : '',
];
[$rows, $total] = OrderService::adminList($f, $page, $size);
AdminPage::header('Orders', 'orders');
?>
<h1 class="h3 mb-3">Orders</h1>
<form class="row g-2 mb-3" method="get">
  <div class="col-md-3"><label class="visually-hidden" for="q">Search</label><input class="form-control form-control-sm" id="q" name="q" placeholder="Order no., invoice, phone, name" value="<?= e($f['q']) ?>"></div>
  <div class="col-md-2"><label class="visually-hidden" for="os">Order status</label><select class="form-select form-select-sm" id="os" name="order_status"><option value="">Any order status</option><?php foreach (array_keys(OrderService::TRANSITIONS) as $s): ?><option<?= $f['order_status'] === $s ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
  <div class="col-md-2"><label class="visually-hidden" for="ps">Payment status</label><select class="form-select form-select-sm" id="ps" name="payment_status"><option value="">Any payment status</option><?php foreach (['pending', 'proof_uploaded', 'paid', 'failed', 'refunded'] as $s): ?><option<?= $f['payment_status'] === $s ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
  <div class="col-md-2"><label class="visually-hidden" for="pm">Payment method</label><select class="form-select form-select-sm" id="pm" name="payment_method"><option value="">Any method</option><?php foreach (OrderService::PAYMENT_METHODS as $s): ?><option<?= $f['payment_method'] === $s ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
  <div class="col-md-1"><button class="btn btn-primary btn-sm">Filter</button></div>
</form>
<div class="table-responsive"><table class="table table-sm table-hover bg-white">
  <thead><tr><th>Order</th><th>Date</th><th>Customer</th><th>Method</th><th>Order status</th><th>Payment</th><th class="text-end">Total</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $o): ?>
    <tr><td><a href="<?= e(url('admin/order.php', ['id' => $o['id']])) ?>"><?= e($o['order_number']) ?></a></td><td class="small"><?= e(Time::display($o['created_at'])) ?></td><td><?= e($o['customer_name'] ?: '') ?> <span class="text-muted small"><?= e($o['customer_phone']) ?></span></td><td><?= e($o['payment_method']) ?></td><td><?= e($o['order_status']) ?></td><td><?= e($o['payment_status']) ?></td><td class="text-end"><?= e(inr($o['final_amount'])) ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="7" class="text-center text-muted py-4">No orders found.</td></tr><?php endif; ?>
  </tbody>
</table></div>
<?= AdminPage::pager($total, $page, $size, array_filter($f)) ?>
<?php AdminPage::footer();
