<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Url;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\AuditLogger;
use ManasFresh\Services\ContentService;
use ManasFresh\Services\UploadService;

$admin = AdminPage::start();
$id = AdminPage::intParam('id', false);
$slide = $id ? Database::one('SELECT * FROM hero_slides WHERE id = ?', [$id]) : null;
if (AdminPage::isPost()) {
    $action = (string) AdminPage::post('action', 'save');
    AdminPage::handle(static function () use ($action, $id, $slide, $admin): void {
        if ($action === 'delete') {
            if ($slide === null) {
                throw ApiException::notFound();
            }
            Database::exec('DELETE FROM hero_slides WHERE id = ?', [$id]);
            UploadService::deletePublicImage($slide['image']);
            AuditLogger::log($admin, 'slide.deleted', 'hero_slide', $id, $slide, null);
            return;
        }
        $image = $slide['image'] ?? null;
        if (($file = UploadService::fromFiles('image')) !== null) {
            $image = UploadService::storePublicImage($file, 'slides');
        }
        [$b, $a] = ContentService::saveSlide($id, $_POST, $image);
        if ($b !== null && $b['image'] !== $image) {
            UploadService::deletePublicImage($b['image']);
        }
        AuditLogger::log($admin, $id ? 'slide.updated' : 'slide.created', 'hero_slide', $a['id'], $b, $a);
    }, 'Slide saved.', 'admin/slides.php');
}
$rows = Database::all('SELECT * FROM hero_slides ORDER BY display_order, id');
$v = static fn (string $f, $d = '') => AdminPage::old($f, $slide[$f] ?? $d);
AdminPage::header('Hero slides', 'slides');
?>
<h1 class="h3 mb-3">Hero slides</h1>
<div class="row g-4">
  <div class="col-lg-7"><div class="table-responsive"><table class="table table-sm bg-white"><thead><tr><th></th><th>Title</th><th>Order</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $s): ?><tr><td><?php if ($u = Url::upload($s['image'])): ?><img class="thumb-lg" src="<?= e($u) ?>" alt=""><?php endif; ?></td><td><?= e($s['title']) ?><div class="small text-muted"><?= e($s['button_link'] ?? '') ?></div></td><td><?= (int) $s['display_order'] ?></td><td><?= e($s['status']) ?></td><td><a class="btn btn-outline-primary btn-sm" href="<?= e(url('admin/slides.php', ['id' => $s['id']])) ?>">Edit</a></td></tr><?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="5" class="text-muted text-center py-4">No slides. The home page shows a simple banner instead.</td></tr><?php endif; ?>
  </tbody></table></div></div>
  <div class="col-lg-5">
    <form method="post" enctype="multipart/form-data" class="card card-body" novalidate><?= Csrf::field() ?>
      <h2 class="h6"><?= $slide ? 'Edit slide' : 'New slide' ?></h2>
      <div class="mb-2"><label class="form-label small" for="st">Title</label><input class="form-control form-control-sm<?= AdminPage::invalid('title') ?>" id="st" name="title" maxlength="190" value="<?= e($v('title')) ?>"><?= AdminPage::fieldError('title') ?></div>
      <div class="mb-2"><label class="form-label small" for="ss">Subtitle</label><input class="form-control form-control-sm" id="ss" name="subtitle" maxlength="500" value="<?= e($v('subtitle')) ?>"></div>
      <div class="row g-2 mb-2"><div class="col-6"><label class="form-label small" for="sbt">Button text</label><input class="form-control form-control-sm" id="sbt" name="button_text" maxlength="80" value="<?= e($v('button_text')) ?>"></div>
        <div class="col-6"><label class="form-label small" for="sbl">Button link</label><input class="form-control form-control-sm<?= AdminPage::invalid('button_link') ?>" id="sbl" name="button_link" maxlength="255" placeholder="products.php?featured=1" value="<?= e($v('button_link')) ?>"><?= AdminPage::fieldError('button_link') ?></div></div>
      <div class="row g-2 mb-2"><div class="col-6"><label class="form-label small" for="so">Order</label><input class="form-control form-control-sm" id="so" name="display_order" value="<?= e($v('display_order', '0')) ?>"></div>
        <div class="col-6"><label class="form-label small" for="sstat">Status</label><select class="form-select form-select-sm" id="sstat" name="status"><?php foreach (['active', 'inactive'] as $s): ?><option<?= $v('status', 'active') === $s ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div></div>
      <div class="mb-2"><label class="form-label small" for="si">Image (wide, JPEG/PNG/WebP ≤5 MB)<?= $slide ? '' : ' — required' ?></label><input class="form-control form-control-sm<?= AdminPage::invalid('image') ?>" id="si" type="file" name="image" accept="image/jpeg,image/png,image/webp"><?= AdminPage::fieldError('image') ?></div>
      <div class="d-flex gap-2"><button class="btn btn-success btn-sm" name="action" value="save">Save</button><?php if ($slide): ?><a class="btn btn-outline-secondary btn-sm" href="<?= e(url('admin/slides.php')) ?>">New</a><button class="btn btn-outline-danger btn-sm ms-auto" name="action" value="delete" data-confirm="Delete this slide?">Delete</button><?php endif; ?></div>
    </form>
  </div>
</div>
<?php AdminPage::footer();
