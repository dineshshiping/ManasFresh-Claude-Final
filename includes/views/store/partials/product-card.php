<?php /** @var array $p presented product */ ?>
<div class="col">
  <article class="card h-100 product-card shadow-sm">
    <a href="<?= e(url('product.php', ['slug' => $p['slug']])) ?>" class="ratio ratio-4x3 bg-light d-block">
      <?php if ($p['image_url']): ?>
        <img src="<?= e($p['image_url']) ?>" alt="<?= e($p['name']) ?>" class="object-fit-cover rounded-top" loading="lazy">
      <?php else: ?>
        <span class="d-flex align-items-center justify-content-center text-muted"><i class="bi bi-image fs-1" aria-hidden="true"></i><span class="visually-hidden">No image</span></span>
      <?php endif; ?>
    </a>
    <div class="card-body d-flex flex-column">
      <h3 class="h6 card-title mb-1"><a class="stretched-link-none text-reset text-decoration-none" href="<?= e(url('product.php', ['slug' => $p['slug']])) ?>"><?= e($p['name']) ?></a></h3>
      <?php if ($p['short_description']): ?><p class="small text-muted mb-2 line-clamp-2"><?= e($p['short_description']) ?></p><?php endif; ?>
      <div class="mt-auto">
        <div class="mb-2">
          <span class="fw-semibold"><?= e(inr($p['effective_price'])) ?></span>
          <?php if ($p['sale_price'] !== null): ?><s class="small text-muted ms-1"><?= e(inr($p['price'])) ?></s><?php endif; ?>
        </div>
        <?php if ($p['in_stock']): ?>
          <button type="button" class="btn btn-brand btn-sm w-100" data-add-to-cart="<?= (int) $p['id'] ?>"><i class="bi bi-cart-plus" aria-hidden="true"></i> Add to cart</button>
        <?php else: ?>
          <button type="button" class="btn btn-outline-secondary btn-sm w-100" disabled>Out of stock</button>
        <?php endif; ?>
      </div>
    </div>
  </article>
</div>
