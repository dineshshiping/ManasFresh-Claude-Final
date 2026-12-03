<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Time;
use ManasFresh\Core\Url;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\AuditLogger;
use ManasFresh\Services\ContentService;
use ManasFresh\Services\UploadService;

$admin = AdminPage::start();
$id = AdminPage::intParam('id', false);
$post = $id ? Database::one('SELECT * FROM blog_posts WHERE id = ?', [$id]) : null;
$editing = isset($_GET['new']) || $post !== null || (AdminPage::isPost() && AdminPage::post('action') === 'save');

if (AdminPage::isPost()) {
    $action = (string) AdminPage::post('action', 'save');
    AdminPage::handle(static function () use ($action, $id, $post, $admin) {
        if ($action === 'delete') {
            if ($post === null) {
                throw ApiException::notFound();
            }
            Database::exec('DELETE FROM blog_posts WHERE id = ?', [$id]);
            UploadService::deletePublicImage($post['image']);
            AuditLogger::log($admin, 'blog.deleted', 'blog_post', $id, ['title' => $post['title'], 'slug' => $post['slug']], null);
            return 'admin/blog.php';
        }
        $image = $post['image'] ?? null;
        if (($file = UploadService::fromFiles('image')) !== null) {
            $image = UploadService::storePublicImage($file, 'blog');
        }
        if (AdminPage::post('remove_image') === '1') {
            $image = null;
        }
        [$b, $a] = ContentService::saveBlog($id, $_POST, $image, (int) $admin['id']);
        if ($b !== null && $b['image'] !== $image) {
            UploadService::deletePublicImage($b['image']);
        }
        $strip = static fn (?array $r) => $r ? array_diff_key($r, ['content' => 1]) : null;
        AuditLogger::log($admin, $id ? 'blog.updated' : 'blog.created', 'blog_post', $a['id'], $strip($b), $strip($a));
        return 'admin/blog.php?id=' . (int) $a['id'];
    }, 'Post saved.', 'admin/blog.php');
}

if ($editing) {
    $v = static fn (string $f, $d = '') => AdminPage::old($f, $post[$f] ?? $d);
    AdminPage::header($post ? 'Edit post' : 'New post', 'blog');
    ?>
    <a class="small" href="<?= e(url('admin/blog.php')) ?>">← All posts</a>
    <h1 class="h3 my-3"><?= $post ? 'Edit post' : 'New post' ?></h1>
    <form method="post" enctype="multipart/form-data" class="card card-body" novalidate><?= Csrf::field() ?>
      <div class="row g-3">
        <div class="col-md-8"><label class="form-label" for="bt">Title</label><input class="form-control<?= AdminPage::invalid('title') ?>" id="bt" name="title" maxlength="190" value="<?= e($v('title')) ?>"><?= AdminPage::fieldError('title') ?></div>
        <div class="col-md-4"><label class="form-label" for="bs">Slug</label><input class="form-control mono<?= AdminPage::invalid('slug') ?>" id="bs" name="slug" maxlength="190" data-slug-source="bt" value="<?= e($v('slug')) ?>"><?= AdminPage::fieldError('slug') ?></div>
        <div class="col-12"><label class="form-label" for="be">Excerpt</label><input class="form-control" id="be" name="excerpt" maxlength="500" value="<?= e($v('excerpt')) ?>"></div>
        <div class="col-12"><label class="form-label" for="bc">Content (HTML; scripts, styles, iframes and event handlers are removed)</label><textarea class="form-control mono<?= AdminPage::invalid('content') ?>" id="bc" name="content" rows="14"><?= e($v('content')) ?></textarea><?= AdminPage::fieldError('content') ?></div>
        <div class="col-md-4"><label class="form-label" for="bst">Status</label><select class="form-select" id="bst" name="status"><?php foreach (['draft', 'published', 'inactive'] as $s): ?><option<?= $v('status', 'draft') === $s ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
        <div class="col-md-8"><label class="form-label" for="bi">Cover image</label><input class="form-control<?= AdminPage::invalid('image') ?>" type="file" id="bi" name="image" accept="image/jpeg,image/png,image/webp"><?= AdminPage::fieldError('image') ?>
          <?php if ($post && ($u = Url::upload($post['image']))): ?><div class="d-flex align-items-center gap-2 mt-2"><img class="thumb-lg" src="<?= e($u) ?>" alt=""><div class="form-check"><input class="form-check-input" type="checkbox" name="remove_image" value="1" id="brm"><label class="form-check-label small" for="brm">Remove</label></div></div><?php endif; ?></div>
      </div>
      <div class="d-flex gap-2 mt-3"><button class="btn btn-success" name="action" value="save">Save</button>
        <?php if ($post): ?><a class="btn btn-outline-secondary" target="_blank" rel="noopener" href="<?= e(url('blog.php', ['slug' => $post['slug']])) ?>">View</a><button class="btn btn-outline-danger ms-auto" name="action" value="delete" data-confirm="Delete this post permanently?" data-confirm-label="Delete">Delete</button><?php endif; ?></div>
    </form>
    <?php
    AdminPage::footer();
    exit;
}
$rows = Database::all('SELECT id, title, slug, status, views, published_at, updated_at FROM blog_posts ORDER BY id DESC LIMIT 200');
AdminPage::header('Blog', 'blog');
?>
<div class="d-flex justify-content-between align-items-center mb-3"><h1 class="h3 mb-0">Blog posts</h1><a class="btn btn-success btn-sm" href="<?= e(url('admin/blog.php', ['new' => 1])) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> New post</a></div>
<div class="table-responsive"><table class="table table-sm bg-white"><thead><tr><th>Title</th><th>Status</th><th>Published</th><th class="text-end">Views</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $b): ?><tr><td><?= e($b['title']) ?><div class="small text-muted mono"><?= e($b['slug']) ?></div></td><td><?= e($b['status']) ?></td><td class="small"><?= e(Time::display($b['published_at']) ?: '—') ?></td><td class="text-end"><?= (int) $b['views'] ?></td><td><a class="btn btn-outline-primary btn-sm" href="<?= e(url('admin/blog.php', ['id' => $b['id']])) ?>">Edit</a></td></tr><?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="5" class="text-muted text-center py-4">No posts yet.</td></tr><?php endif; ?>
</tbody></table></div>
<?php AdminPage::footer();
