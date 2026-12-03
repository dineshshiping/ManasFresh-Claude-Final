<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Database;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Url;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\CatalogService;

AdminPage::start();
[$page, $size] = AdminPage::page();
$q = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100) : '';
$status = in_array($_GET['status'] ?? '', ['active', 'inactive', 'draft'], true) ? $_GET['status'] : '';
$cat = isset($_GET['category_id']) && ctype_digit((string) $_GET['category_id']) ? (int) $_GET['category_id'] : null;
$low = ($_GET['low_stock'] ?? '') === '1';
$where = ['1=1'];
$params = [];
if ($q !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $where[] = '(p.name LIKE ? OR p.sku LIKE ?)';
    array_push($params, $like, $like);
}
if ($status !== '') {
    $where[] = 'p.status = ?';
    $params[] = $status;
}
if ($cat !== null) {
    $where[] = 'p.category_id = ?';
    $params[] = $cat;
}
if ($low) {
    $where[] = 'p.stock <= ?';
    $params[] = Settings::int('low_stock_threshold', 5);
}
$w = implode(' AND ', $where);
$total = (int) Database::value("SELECT COUNT(*) FROM products p WHERE $w", $params);
$rows = Database::all("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE $w ORDER BY p.id DESC LIMIT ? OFFSET ?", [...$params, $size, ($page - 1) * $size]);
$cats = Database::all('SELECT id, name FROM categories ORDER BY name');
AdminPage::header('Products', 'products');
?>
<div class="d-flex justify-content-between align-items-center mb-3"><h1 class="h3 mb-0">Products</h1><a class="btn btn-success btn-sm" href="<?= e(url('admin/product-edit.php')) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> New product</a></div>
<form class="row g-2 mb-3" method="get">
  <div class="col-md-4"><label class="visually-hidden" for="q">Search</label><input class="form-control form-control-sm" id="q" name="q" placeholder="Name or SKU" value="<?= e($q) ?>"></div>
  <div class="col-md-2"><label class="visually-hidden" for="st">Status</label><select class="form-select form-select-sm" id="st" name="status"><option value="">Any status</option><?php foreach (['active', 'inactive', 'draft'] as $s): ?><option<?= $status === $s ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
  <div class="col-md-3"><label class="visually-hidden" for="ct">Category</label><select class="form-select form-select-sm" id="ct" name="category_id"><option value="">Any category</option><?php foreach ($cats as $c): ?><option value="<?= (int) $c['id'] ?>"<?= $cat === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
  <div class="col-md-2 form-check ms-2"><input class="form-check-input" type="checkbox" id="ls" name="low_stock" value="1"<?= $low ? ' checked' : '' ?>><label class="form-check-label small" for="ls">Low stock</label></div>
  <div class="col-md-1"><button class="btn btn-primary btn-sm">Filter</button></div>
</form>
<div class="table-responsive"><table class="table table-sm table-hover bg-white">
  <thead><tr><th></th><th>Name</th><th>SKU</th><th>Category</th><th class="text-end">Price</th><th class="text-end">Sale</th><th class="text-end">Stock</th><th>GST</th><th>Status</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($rows as $p): $img = CatalogService::images($p['images'])[0] ?? null; ?>
    <tr>
      <td><?php if ($img && ($u = Url::upload($img))): ?><img class="thumb" src="<?= e($u) ?>" alt=""><?php endif; ?></td>
      <td><?= e($p['name']) ?><?= (int) $p['is_featured'] ? ' <span class="badge text-bg-warning">featured</span>' : '' ?></td>
      <td class="mono"><?= e($p['sku']) ?></td><td><?= e($p['category_name'] ?? '—') ?></td>
      <td class="text-end"><?= e(inr($p['price'])) ?></td><td class="text-end"><?= $p['sale_price'] !== null ? e(inr($p['sale_price'])) : '—' ?></td>
      <td class="text-end"><span class="badge text-bg-<?= (int) $p['stock'] === 0 ? 'danger' : ((int) $p['stock'] <= Settings::int('low_stock_threshold', 5) ? 'warning' : 'light') ?>"><?= (int) $p['stock'] ?></span></td>
      <td><?= e($p['gst_percent']) ?>%</td><td><?= e($p['status']) ?></td>
      <td><a class="btn btn-outline-primary btn-sm" href="<?= e(url('admin/product-edit.php', ['id' => $p['id']])) ?>">Edit</a></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="10" class="text-center text-muted py-4">No products found.</td></tr><?php endif; ?>
  </tbody>
</table></div>
<?= AdminPage::pager($total, $page, $size, array_filter(['q' => $q, 'status' => $status, 'category_id' => $cat, 'low_stock' => $low ? '1' : null])) ?>
<?php AdminPage::footer();
