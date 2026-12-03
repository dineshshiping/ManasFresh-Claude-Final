<?php /** @var array $categories */ ?>
<h1 class="h3 mb-4">Categories</h1>
<?php if ($categories): ?>
<div class="row row-cols-1 row-cols-sm-2 row-cols-lg-3 g-3">
  <?php foreach ($categories as $c): ?>
  <div class="col">
    <a class="card h-100 text-decoration-none category-card" href="<?= e(url('products.php', ['category' => $c['slug']])) ?>">
      <?php if ($c['image_url']): ?><img src="<?= e($c['image_url']) ?>" alt="" class="card-img-top object-fit-cover category-img" loading="lazy"><?php endif; ?>
      <div class="card-body">
        <h2 class="h5 text-body"><?= e($c['name']) ?></h2>
        <?php if ($c['description']): ?><p class="text-muted small mb-1"><?= e($c['description']) ?></p><?php endif; ?>
        <span class="small text-brand"><?= (int) $c['product_count'] ?> products →</span>
      </div>
    </a>
  </div>
  <?php endforeach; ?>
</div>
<?php else: ?>
<div class="empty-state">No categories yet.</div>
<?php endif; ?>
