<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Database;
use ManasFresh\Core\Settings;
use ManasFresh\Http\AdminPage;

AdminPage::start();
$m = Database::one("SELECT
    (SELECT COUNT(*) FROM orders WHERE created_at >= UTC_DATE()) AS orders_today,
    (SELECT COALESCE(SUM(final_amount),0) FROM orders WHERE order_status <> 'cancelled' AND created_at >= UTC_DATE()) AS revenue_today,
    (SELECT COALESCE(SUM(final_amount),0) FROM orders WHERE order_status <> 'cancelled' AND created_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY) AS revenue_30d,
    (SELECT COUNT(*) FROM orders WHERE order_status IN ('pending','confirmed','processing')) AS open_orders,
    (SELECT COUNT(*) FROM orders WHERE payment_status = 'proof_uploaded') AS proofs_waiting,
    (SELECT COUNT(*) FROM wallet_requests WHERE status = 'pending') AS wallet_pending,
    (SELECT COUNT(*) FROM users WHERE is_admin = 0) AS customers,
    (SELECT COUNT(*) FROM products WHERE status = 'active' AND stock <= ?) AS low_stock", [Settings::int('low_stock_threshold', 5)]);
$recent = Database::all('SELECT o.id, o.order_number, o.final_amount, o.order_status, o.payment_status, o.payment_method, o.created_at, u.phone FROM orders o JOIN users u ON u.id = o.user_id ORDER BY o.id DESC LIMIT 10');
$lowStock = Database::all("SELECT id, name, sku, stock FROM products WHERE status = 'active' AND stock <= ? ORDER BY stock ASC, id ASC LIMIT 10", [Settings::int('low_stock_threshold', 5)]);
AdminPage::header('Dashboard', 'dashboard');
$cards = [
    ['Orders today', (string) $m['orders_today'], 'admin/orders.php'],
    ['Revenue today', inr($m['revenue_today']), 'admin/orders.php'],
    ['Revenue (30 days)', inr($m['revenue_30d']), 'admin/orders.php'],
    ['Open orders', (string) $m['open_orders'], 'admin/orders.php?order_status=pending'],
    ['Payment proofs to review', (string) $m['proofs_waiting'], 'admin/orders.php?payment_status=proof_uploaded'],
    ['Wallet requests pending', (string) $m['wallet_pending'], 'admin/wallet-requests.php'],
    ['Customers', (string) $m['customers'], 'admin/users.php?role=customer'],
    ['Low-stock products', (string) $m['low_stock'], 'admin/products.php?low_stock=1'],
];
?>
<h1 class="h3 mb-4">Dashboard</h1>
<div class="row row-cols-2 row-cols-md-4 g-3 mb-4">
  <?php foreach ($cards as [$label, $value, $href]): ?>
  <div class="col"><a class="card card-body metric h-100 text-decoration-none text-body" href="<?= e(url($href)) ?>"><div class="small text-muted"><?= e($label) ?></div><div class="fs-4 fw-semibold"><?= e($value) ?></div></a></div>
  <?php endforeach; ?>
</div>
<div class="row g-4">
  <div class="col-lg-8"><div class="card"><div class="card-body">
    <h2 class="h6">Recent orders</h2>
    <?php if ($recent): ?>
    <div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Order</th><th>Customer</th><th>Method</th><th>Status</th><th>Payment</th><th class="text-end">Total</th></tr></thead><tbody>
      <?php foreach ($recent as $o): ?><tr><td><a href="<?= e(url('admin/order.php', ['id' => $o['id']])) ?>"><?= e($o['order_number']) ?></a></td><td><?= e($o['phone']) ?></td><td><?= e($o['payment_method']) ?></td><td><?= e($o['order_status']) ?></td><td><?= e($o['payment_status']) ?></td><td class="text-end"><?= e(inr($o['final_amount'])) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php else: ?><p class="text-muted mb-0">No orders yet.</p><?php endif; ?>
  </div></div></div>
  <div class="col-lg-4"><div class="card"><div class="card-body">
    <h2 class="h6">Low stock</h2>
    <?php if ($lowStock): ?><ul class="list-unstyled small mb-0"><?php foreach ($lowStock as $p): ?><li class="d-flex justify-content-between"><a href="<?= e(url('admin/product-edit.php', ['id' => $p['id']])) ?>"><?= e($p['name']) ?></a><span class="badge text-bg-<?= (int) $p['stock'] === 0 ? 'danger' : 'warning' ?>"><?= (int) $p['stock'] ?></span></li><?php endforeach; ?></ul>
    <?php else: ?><p class="text-muted small mb-0">All products are well stocked.</p><?php endif; ?>
  </div></div></div>
</div>
<?php AdminPage::footer();
