<?php /** @var array $slides @var array $categories @var array $featured */ ?>
<?php if ($slides): ?>
<div id="heroCarousel" class="carousel slide mb-5 rounded overflow-hidden" data-bs-ride="carousel" aria-label="Featured offers">
  <div class="carousel-indicators">
    <?php foreach ($slides as $i => $s): ?>
      <button type="button" data-bs-target="#heroCarousel" data-bs-slide-to="<?= $i ?>"<?= $i === 0 ? ' class="active" aria-current="true"' : '' ?> aria-label="Slide <?= $i + 1 ?>"></button>
    <?php endforeach; ?>
  </div>
  <div class="carousel-inner">
    <?php foreach ($slides as $i => $s): ?>
      <div class="carousel-item<?= $i === 0 ? ' active' : '' ?>">
        <img src="<?= e($s['image_url']) ?>" class="d-block w-100 hero-img" alt="">
        <div class="carousel-caption text-start hero-caption">
          <h2 class="fw-bold"><?= e($s['title']) ?></h2>
          <?php if ($s['subtitle']): ?><p><?= e($s['subtitle']) ?></p><?php endif; ?>
          <?php if ($s['button_text'] && $s['button_link']): ?><a class="btn btn-brand" href="<?= e($s['button_link']) ?>"><?= e($s['button_text']) ?></a><?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
  <?php if (count($slides) > 1): ?>
  <button class="carousel-control-prev" type="button" data-bs-target="#heroCarousel" data-bs-slide="prev"><span class="carousel-control-prev-icon" aria-hidden="true"></span><span class="visually-hidden">Previous</span></button>
  <button class="carousel-control-next" type="button" data-bs-target="#heroCarousel" data-bs-slide="next"><span class="carousel-control-next-icon" aria-hidden="true"></span><span class="visually-hidden">Next</span></button>
  <?php endif; ?>
</div>
<?php else: ?>
<section class="hero-fallback rounded p-5 mb-5 text-white">
  <h1 class="display-6 fw-bold"><?= e($siteName) ?></h1>
  <p class="lead mb-4"><?= e(\ManasFresh\Core\Settings::get('site_tagline') ?: 'Pure organic products') ?></p>
  <a class="btn btn-light" href="<?= e(url('products.php')) ?>">Shop now</a>
</section>
<?php endif; ?>

<section class="mb-5" aria-labelledby="catHeading">
  <div class="d-flex justify-content-between align-items-center mb-3">
    <h2 id="catHeading" class="h4 mb-0">Shop by category</h2>
    <a href="<?= e(url('categories.php')) ?>">All categories</a>
  </div>
  <?php if ($categories): ?>
  <div class="row row-cols-2 row-cols-md-4 g-3">
    <?php foreach (array_slice($categories, 0, 8) as $c): ?>
      <div class="col"><a class="card h-100 text-decoration-none category-card" href="<?= e(url('products.php', ['category' => $c['slug']])) ?>">
        <div class="card-body text-center"><i class="bi bi-flower1 fs-2 text-brand" aria-hidden="true"></i><div class="fw-semibold mt-2 text-body"><?= e($c['name']) ?></div><div class="small text-muted"><?= (int) $c['product_count'] ?> products</div></div>
      </a></div>
    <?php endforeach; ?>
  </div>
  <?php else: ?><p class="text-muted">Categories will appear here soon.</p><?php endif; ?>
</section>

<section aria-labelledby="featHeading">
  <div class="d-flex justify-content-between align-items-center mb-3">
    <h2 id="featHeading" class="h4 mb-0">Featured products</h2>
    <a href="<?= e(url('products.php', ['featured' => '1'])) ?>">View all</a>
  </div>
  <?php if ($featured): ?>
  <div class="row row-cols-2 row-cols-md-3 row-cols-lg-4 g-3">
    <?php foreach ($featured as $p) { require __DIR__ . '/partials/product-card.php'; } ?>
  </div>
  <?php else: ?><div class="empty-state">No featured products yet. <a href="<?= e(url('products.php')) ?>">Browse the shop</a>.</div><?php endif; ?>
</section>
