<?php /** @var array $result */ ?>
<h1 class="h3 mb-4">Blog</h1>
<?php if ($result['items']): ?>
<div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-4">
  <?php foreach ($result['items'] as $b): ?>
  <div class="col"><article class="card h-100 shadow-sm">
    <?php if ($b['image_url']): ?><img src="<?= e($b['image_url']) ?>" class="card-img-top object-fit-cover blog-img" alt="" loading="lazy"><?php endif; ?>
    <div class="card-body">
      <h2 class="h5"><a class="text-reset text-decoration-none" href="<?= e(url('blog.php', ['slug' => $b['slug']])) ?>"><?= e($b['title']) ?></a></h2>
      <p class="small text-muted mb-2"><time datetime="<?= e($b['published_at']) ?>"><?= e(\ManasFresh\Core\Time::display(str_replace(['T', 'Z'], [' ', ''], (string) $b['published_at']), 'd M Y')) ?></time></p>
      <p class="mb-0"><?= e($b['excerpt']) ?></p>
    </div>
  </article></div>
  <?php endforeach; ?>
</div>
<?php if ($result['total_pages'] > 1): ?>
<nav class="mt-4" aria-label="Blog pages"><ul class="pagination justify-content-center">
  <?php for ($i = 1; $i <= $result['total_pages']; $i++): ?><li class="page-item<?= $i === $result['page'] ? ' active' : '' ?>"><a class="page-link" href="<?= e(url('blogs.php', ['page' => $i])) ?>"><?= $i ?></a></li><?php endfor; ?>
</ul></nav>
<?php endif; ?>
<?php else: ?>
<div class="empty-state">No articles published yet.</div>
<?php endif; ?>
