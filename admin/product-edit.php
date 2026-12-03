<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Url;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\AuditLogger;
use ManasFresh\Services\CatalogService;
use ManasFresh\Services\UploadService;

$admin = AdminPage::start();
$id = AdminPage::intParam('id', false);
$product = $id !== null ? Database::one('SELECT * FROM products WHERE id = ?', [$id]) : null;
if ($id !== null && $product === null) {
    http_response_code(404);
    exit('Product not found.');
}
const MAX_IMAGES = 8;

if (AdminPage::isPost()) {
    $action = (string) AdminPage::post('action', 'save');
    AdminPage::handle(static function () use ($action, $id, $product, $admin): ?string {
        if ($action === 'stock') {
            $new = AdminPage::post('stock');
            if (!is_string($new) || !ctype_digit($new)) {
                throw ApiException::validation(['stock' => 'Enter a whole number.']);
            }
            [$b, $a] = CatalogService::adjustStock((int) $id, (int) $new);
            AuditLogger::log($admin, 'inventory.adjusted', 'product', $id, ['stock' => (int) $b['stock']], ['stock' => (int) $a['stock'], 'reason' => mb_substr((string) AdminPage::post('reason'), 0, 200)]);
            return null;
        }
        $d = CatalogService::validateProduct($_POST + ['is_featured' => '0']);
        $images = $product ? CatalogService::images($product['images']) : [];
        $remove = is_array($_POST['remove_images'] ?? null) ? $_POST['remove_images'] : [];
        $removed = array_values(array_intersect($images, $remove));
        $images = array_values(array_diff($images, $removed));
        $new = [];
        if (isset($_FILES['images']) && is_array($_FILES['images']['name'] ?? null)) {
            foreach ($_FILES['images']['name'] as $i => $name) {
                if (($_FILES['images']['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                if (count($images) + count($new) >= MAX_IMAGES) {
                    throw ApiException::validation(['images' => 'At most ' . MAX_IMAGES . ' images per product.']);
                }
                $file = ['name' => $name, 'type' => $_FILES['images']['type'][$i], 'tmp_name' => $_FILES['images']['tmp_name'][$i], 'error' => $_FILES['images']['error'][$i], 'size' => $_FILES['images']['size'][$i]];
                $new[] = UploadService::storePublicImage($file, 'products', 'images');
            }
        }
        try {
            [$before, $after] = CatalogService::saveProduct($id, $d, array_merge($images, $new));
        } catch (\Throwable $e) {
            foreach ($new as $n) {
                UploadService::deletePublicImage($n);
            }
            throw $e;
        }
        foreach ($removed as $r) {
            UploadService::deletePublicImage($r);
        }
        $action = $id === null ? 'product.created' : 'product.updated';
        AuditLogger::log($admin, $action, 'product', $after['id'], $before ? array_diff_key($before, ['description' => 1]) : null, array_diff_key($after, ['description' => 1]));
        if ($before !== null && (int) $before['stock'] !== (int) $after['stock']) {
            AuditLogger::log($admin, 'inventory.adjusted', 'product', $after['id'], ['stock' => (int) $before['stock']], ['stock' => (int) $after['stock']]);
        }
        return 'admin/product-edit.php?id=' . (int) $after['id'];
    }, $action === 'stock' ? 'Stock updated.' : 'Product saved.', 'admin/product-edit.php?id=' . ($id ?? ''));
}
$cats = Database::all('SELECT id, name FROM categories ORDER BY name');
$v = static fn (string $f, $d = '') => AdminPage::old($f, $product[$f] ?? $d);
AdminPage::header($product ? 'Edit product' : 'New product', 'products');
?>
<a class="small" href="<?= e(url('admin/products.php')) ?>">← Products</a>
<h1 class="h3 my-3"><?= $product ? e($product['name']) : 'New product' ?></h1>
<form method="post" enctype="multipart/form-data" class="card card-body mb-4" novalidate>
  <?= Csrf::field() ?><input type="hidden" name="action" value="save">
  <div class="row g-3">
    <div class="col-md-6"><label class="form-label" for="pname">Name</label><input class="form-control<?= AdminPage::invalid('name') ?>" id="pname" name="name" required maxlength="190" value="<?= e($v('name')) ?>"><?= AdminPage::fieldError('name') ?></div>
    <div class="col-md-3"><label class="form-label" for="psku">SKU</label><input class="form-control mono<?= AdminPage::invalid('sku') ?>" id="psku" name="sku" required maxlength="80" value="<?= e($v('sku')) ?>"><?= AdminPage::fieldError('sku') ?></div>
    <div class="col-md-3"><label class="form-label" for="pslug">Slug</label><input class="form-control mono<?= AdminPage::invalid('slug') ?>" id="pslug" name="slug" maxlength="190" data-slug-source="pname" value="<?= e($v('slug')) ?>"><?= AdminPage::fieldError('slug') ?></div>
    <div class="col-md-4"><label class="form-label" for="pcat">Category</label><select class="form-select<?= AdminPage::invalid('category_id') ?>" id="pcat" name="category_id"><option value="">None</option><?php foreach ($cats as $c): ?><option value="<?= (int) $c['id'] ?>"<?= (string) $v('category_id') === (string) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select><?= AdminPage::fieldError('category_id') ?></div>
    <div class="col-md-2"><label class="form-label" for="pstatus">Status</label><select class="form-select" id="pstatus" name="status"><?php foreach (['draft', 'active', 'inactive'] as $s): ?><option<?= $v('status', 'draft') === $s ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label" for="pprice">Price ₹ (incl. GST)</label><input class="form-control<?= AdminPage::invalid('price') ?>" id="pprice" name="price" inputmode="decimal" required value="<?= e($v('price')) ?>"><?= AdminPage::fieldError('price') ?></div>
    <div class="col-md-2"><label class="form-label" for="psale">Sale price ₹</label><input class="form-control<?= AdminPage::invalid('sale_price') ?>" id="psale" name="sale_price" inputmode="decimal" value="<?= e($v('sale_price')) ?>"><?= AdminPage::fieldError('sale_price') ?></div>
    <div class="col-md-2"><label class="form-label" for="pgst">GST %</label><input class="form-control<?= AdminPage::invalid('gst_percent') ?>" id="pgst" name="gst_percent" inputmode="decimal" required value="<?= e($v('gst_percent', '0')) ?>"><?= AdminPage::fieldError('gst_percent') ?></div>
    <div class="col-md-2"><label class="form-label" for="phsn">HSN code</label><input class="form-control<?= AdminPage::invalid('hsn_code') ?>" id="phsn" name="hsn_code" inputmode="numeric" maxlength="8" value="<?= e($v('hsn_code')) ?>"><?= AdminPage::fieldError('hsn_code') ?></div>
    <div class="col-md-2"><label class="form-label" for="pstock">Stock</label><input class="form-control<?= AdminPage::invalid('stock') ?>" id="pstock" name="stock" inputmode="numeric" required value="<?= e($v('stock', '0')) ?>"><?= AdminPage::fieldError('stock') ?></div>
    <div class="col-md-2"><label class="form-label" for="pweight">Weight (kg)</label><input class="form-control<?= AdminPage::invalid('weight') ?>" id="pweight" name="weight" inputmode="decimal" required value="<?= e($v('weight', '0')) ?>"><?= AdminPage::fieldError('weight') ?></div>
    <div class="col-md-2"><label class="form-label" for="plen">Length (cm)</label><input class="form-control<?= AdminPage::invalid('length') ?>" id="plen" name="length" inputmode="decimal" required value="<?= e($v('length', '0')) ?>"><?= AdminPage::fieldError('length') ?></div>
    <div class="col-md-2"><label class="form-label" for="pwid">Width (cm)</label><input class="form-control<?= AdminPage::invalid('width') ?>" id="pwid" name="width" inputmode="decimal" required value="<?= e($v('width', '0')) ?>"><?= AdminPage::fieldError('width') ?></div>
    <div class="col-md-2"><label class="form-label" for="phei">Height (cm)</label><input class="form-control<?= AdminPage::invalid('height') ?>" id="phei" name="height" inputmode="decimal" required value="<?= e($v('height', '0')) ?>"><?= AdminPage::fieldError('height') ?></div>
    <div class="col-md-2 d-flex align-items-end"><div class="form-check"><input class="form-check-input" type="checkbox" id="pfeat" name="is_featured" value="1"<?= $v('is_featured', '0') === '1' ? ' checked' : '' ?>><label class="form-check-label" for="pfeat">Featured</label></div></div>
    <div class="col-12"><label class="form-label" for="pshort">Short description</label><input class="form-control<?= AdminPage::invalid('short_description') ?>" id="pshort" name="short_description" maxlength="500" value="<?= e($v('short_description')) ?>"><?= AdminPage::fieldError('short_description') ?></div>
    <div class="col-12"><label class="form-label" for="pdesc">Description (allowed: p, br, strong, em, ul, ol, li, h2-h4, a, img, table)</label><textarea class="form-control mono" id="pdesc" name="description" rows="6"><?= e($v('description')) ?></textarea></div>
    <div class="col-12">
      <label class="form-label" for="pimgs">Add images (JPEG/PNG/WebP, ≤5 MB each, max <?= MAX_IMAGES ?>)</label>
      <input class="form-control<?= AdminPage::invalid('images') ?>" id="pimgs" type="file" name="images[]" accept="image/jpeg,image/png,image/webp" multiple><?= AdminPage::fieldError('images') ?>
      <?php if ($product): ?><div class="d-flex flex-wrap gap-3 mt-2"><?php foreach (CatalogService::images($product['images']) as $img): if (!($u = Url::upload($img))) { continue; } ?>
        <div class="text-center"><img class="thumb-lg" src="<?= e($u) ?>" alt=""><div class="form-check small"><input class="form-check-input" type="checkbox" name="remove_images[]" value="<?= e($img) ?>" id="rm<?= e(md5($img)) ?>"><label class="form-check-label" for="rm<?= e(md5($img)) ?>">Remove</label></div></div>
      <?php endforeach; ?></div><?php endif; ?>
    </div>
  </div>
  <div class="mt-3"><button class="btn btn-success" type="submit">Save product</button></div>
</form>
<?php if ($product): ?>
<form method="post" class="card card-body" novalidate>
  <?= Csrf::field() ?><input type="hidden" name="action" value="stock">
  <h2 class="h6">Quick inventory adjustment</h2>
  <div class="row g-2 align-items-end">
    <div class="col-md-2"><label class="form-label small" for="qs">New stock</label><input class="form-control form-control-sm" id="qs" name="stock" inputmode="numeric" value="<?= (int) $product['stock'] ?>"></div>
    <div class="col-md-6"><label class="form-label small" for="qr">Reason</label><input class="form-control form-control-sm" id="qr" name="reason" maxlength="200" placeholder="e.g. new batch received"></div>
    <div class="col-md-2"><button class="btn btn-outline-primary btn-sm" data-confirm="Set stock to the new value? This is recorded in the audit log.">Update stock</button></div>
  </div>
</form>
<?php endif; ?>
<?php AdminPage::footer();
