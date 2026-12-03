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
$editId = AdminPage::intParam('id', false);
$editing = $editId !== null ? Database::one('SELECT * FROM categories WHERE id = ?', [$editId]) : null;

if (AdminPage::isPost()) {
    $action = (string) AdminPage::post('action', 'save');
    AdminPage::handle(static function () use ($action, $editId, $editing, $admin): void {
        if ($action === 'delete') {
            if ($editing === null) {
                throw ApiException::notFound();
            }
            $count = (int) Database::value('SELECT COUNT(*) FROM products WHERE category_id = ?', [$editId]);
            if ($count > 0) {
                throw ApiException::conflict('CATEGORY_IN_USE', "This category has $count product(s). Move them or set the category inactive instead.");
            }
            Database::exec('DELETE FROM categories WHERE id = ?', [$editId]);
            UploadService::deletePublicImage($editing['image']);
            AuditLogger::log($admin, 'category.deleted', 'category', $editId, $editing, null);
            return;
        }
        $d = CatalogService::validateCategory($_POST + ['status' => 'active']);
        $image = $editing['image'] ?? null;
        $file = UploadService::fromFiles('image');
        if ($file !== null) {
            $image = UploadService::storePublicImage($file, 'categories');
        }
        if (AdminPage::post('remove_image') === '1') {
            $image = null;
        }
        [$before, $after] = CatalogService::saveCategory($editId, $d, $image);
        if ($before !== null && $before['image'] !== $image) {
            UploadService::deletePublicImage($before['image']);
        }
        AuditLogger::log($admin, $editId ? 'category.updated' : 'category.created', 'category', $after['id'], $before, $after);
    }, $action === 'delete' ? 'Category deleted.' : 'Category saved.', 'admin/categories.php');
}
$rows = Database::all('SELECT c.*, p.name AS parent_name, (SELECT COUNT(*) FROM products x WHERE x.category_id = c.id) AS products FROM categories c LEFT JOIN categories p ON p.id = c.parent_id ORDER BY c.display_order, c.name');
$val = static fn (string $f, $d = '') => AdminPage::old($f, $editing[$f] ?? $d);
AdminPage::header('Categories', 'categories');
?>
<h1 class="h3 mb-3">Categories</h1>
<div class="row g-4">
  <div class="col-lg-7">
    <div class="table-responsive"><table class="table table-sm bg-white">
      <thead><tr><th></th><th>Name</th><th>Slug</th><th>Parent</th><th>Order</th><th>Status</th><th>Products</th><th></th></tr></thead>
      <tbody><?php foreach ($rows as $c): ?>
        <tr><td><?php if ($u = Url::upload($c['image'])): ?><img class="thumb" src="<?= e($u) ?>" alt=""><?php endif; ?></td><td><?= e($c['name']) ?></td><td class="mono"><?= e($c['slug']) ?></td><td><?= e($c['parent_name'] ?? '—') ?></td><td><?= (int) $c['display_order'] ?></td><td><?= e($c['status']) ?></td><td><?= (int) $c['products'] ?></td><td><a class="btn btn-outline-primary btn-sm" href="<?= e(url('admin/categories.php', ['id' => $c['id']])) ?>">Edit</a></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
  </div>
  <div class="col-lg-5">
    <form method="post" enctype="multipart/form-data" class="card card-body" novalidate>
      <?= Csrf::field() ?>
      <h2 class="h5"><?= $editing ? 'Edit category' : 'New category' ?></h2>
      <div class="mb-2"><label class="form-label" for="cname">Name</label><input class="form-control<?= AdminPage::invalid('name') ?>" id="cname" name="name" maxlength="150" required value="<?= e($val('name')) ?>"><?= AdminPage::fieldError('name') ?></div>
      <div class="mb-2"><label class="form-label" for="cslug">Slug</label><input class="form-control mono<?= AdminPage::invalid('slug') ?>" id="cslug" name="slug" maxlength="190" data-slug-source="cname" value="<?= e($val('slug')) ?>"><?= AdminPage::fieldError('slug') ?></div>
      <div class="mb-2"><label class="form-label" for="cdesc">Description</label><textarea class="form-control" id="cdesc" name="description" rows="2" maxlength="2000"><?= e($val('description')) ?></textarea></div>
      <div class="row g-2 mb-2">
        <div class="col-6"><label class="form-label" for="cparent">Parent</label><select class="form-select<?= AdminPage::invalid('parent_id') ?>" id="cparent" name="parent_id"><option value="">None</option><?php foreach ($rows as $c): if ((int) $c['id'] === $editId) { continue; } ?><option value="<?= (int) $c['id'] ?>"<?= (string) $val('parent_id') === (string) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select><?= AdminPage::fieldError('parent_id') ?></div>
        <div class="col-3"><label class="form-label" for="corder">Order</label><input class="form-control" id="corder" name="display_order" inputmode="numeric" value="<?= e($val('display_order', '0')) ?>"></div>
        <div class="col-3"><label class="form-label" for="cstatus">Status</label><select class="form-select" id="cstatus" name="status"><?php foreach (['active', 'inactive'] as $s): ?><option<?= $val('status', 'active') === $s ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="mb-3"><label class="form-label" for="cimg">Image (JPEG/PNG/WebP, ≤5 MB)</label><input class="form-control<?= AdminPage::invalid('image') ?>" id="cimg" type="file" name="image" accept="image/jpeg,image/png,image/webp"><?= AdminPage::fieldError('image') ?>
        <?php if ($editing && $editing['image']): ?><div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="remove_image" value="1" id="crm"><label class="form-check-label small" for="crm">Remove current image</label></div><?php endif; ?></div>
      <div class="d-flex gap-2">
        <button class="btn btn-success" type="submit" name="action" value="save">Save</button>
        <?php if ($editing): ?><a class="btn btn-outline-secondary" href="<?= e(url('admin/categories.php')) ?>">New</a>
        <button class="btn btn-outline-danger ms-auto" type="submit" name="action" value="delete" data-confirm="Delete this category? Only empty categories can be deleted." data-confirm-label="Delete">Delete</button><?php endif; ?>
      </div>
    </form>
  </div>
</div>
<?php AdminPage::footer();
