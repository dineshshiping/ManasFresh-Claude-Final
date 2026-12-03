<?php /** @var array $p presented product with detail */ ?>
<nav aria-label="breadcrumb"><ol class="breadcrumb small">
  <li class="breadcrumb-item"><a href="<?= e(url()) ?>">Home</a></li>
  <?php if ($p['category']): ?><li class="breadcrumb-item"><a href="<?= e(url('products.php', ['category' => $p['category']['slug']])) ?>"><?= e($p['category']['name']) ?></a></li><?php endif; ?>
  <li class="breadcrumb-item active" aria-current="page"><?= e($p['name']) ?></li>
</ol></nav>
<div class="row g-4">
  <div class="col-md-6">
    <?php if ($p['images']): ?>
      <div id="pGallery" class="carousel slide rounded border overflow-hidden" aria-label="Product images">
        <div class="carousel-inner">
          <?php foreach ($p['images'] as $i => $img): ?>
            <div class="carousel-item<?= $i === 0 ? ' active' : '' ?>"><div class="ratio ratio-1x1 bg-light"><img src="<?= e($img) ?>" class="object-fit-contain" alt="<?= e($p['name']) ?> image <?= $i + 1 ?>"></div></div>
          <?php endforeach; ?>
        </div>
        <?php if (count($p['images']) > 1): ?>
          <button class="carousel-control-prev" type="button" data-bs-target="#pGallery" data-bs-slide="prev"><span class="carousel-control-prev-icon" aria-hidden="true"></span><span class="visually-hidden">Previous image</span></button>
          <button class="carousel-control-next" type="button" data-bs-target="#pGallery" data-bs-slide="next"><span class="carousel-control-next-icon" aria-hidden="true"></span><span class="visually-hidden">Next image</span></button>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div class="ratio ratio-1x1 bg-light rounded border d-flex align-items-center justify-content-center"><span class="d-flex align-items-center justify-content-center text-muted"><i class="bi bi-image fs-1" aria-hidden="true"></i></span></div>
    <?php endif; ?>
  </div>
  <div class="col-md-6">
    <h1 class="h3"><?= e($p['name']) ?></h1>
    <p class="text-muted small mb-2">SKU: <?= e($p['sku']) ?><?= $p['hsn_code'] ? ' · HSN ' . e($p['hsn_code']) : '' ?></p>
    <div class="fs-4 fw-semibold mb-1"><?= e(inr($p['effective_price'])) ?>
      <?php if ($p['sale_price'] !== null): ?><s class="fs-6 text-muted ms-2"><?= e(inr($p['price'])) ?></s><?php endif; ?>
    </div>
    <p class="small text-muted">Inclusive of <?= e($p['gst_percent']) ?>% GST. Shipping calculated at checkout.</p>
    <?php if ($p['short_description']): ?><p><?= e($p['short_description']) ?></p><?php endif; ?>
    <?php if ($p['in_stock']): ?>
      <p class="small <?= $p['low_stock'] ? 'text-warning-emphasis' : 'text-success' ?>"><?= $p['low_stock'] ? 'Only a few left' : 'In stock' ?></p>
      <form class="d-flex gap-2 align-items-end" data-add-form="<?= (int) $p['id'] ?>" novalidate>
        <div>
          <label for="qty" class="form-label small">Quantity</label>
          <input type="number" class="form-control" id="qty" name="quantity" min="1" max="<?= (int) $p['stock_available'] ?>" value="1" required>
        </div>
        <button type="submit" class="btn btn-brand"><i class="bi bi-cart-plus" aria-hidden="true"></i> Add to cart</button>
      </form>
    <?php else: ?>
      <p class="text-danger fw-semibold">Out of stock</p>
    <?php endif; ?>
    <dl class="row small mt-4 mb-0">
      <dt class="col-5 text-muted">Weight</dt><dd class="col-7"><?= e(rtrim(rtrim($p['weight_kg'], '0'), '.')) ?> kg</dd>
      <dt class="col-5 text-muted">Dimensions</dt><dd class="col-7"><?= e($p['dimensions_cm']['length']) ?> × <?= e($p['dimensions_cm']['width']) ?> × <?= e($p['dimensions_cm']['height']) ?> cm</dd>
    </dl>
  </div>
</div>
<?php if ($p['description']): ?>
<section class="mt-5" aria-labelledby="descHeading">
  <h2 id="descHeading" class="h5">Description</h2>
  <div class="rich-content"><?= $p['description'] /* sanitized by HtmlSanitizer */ ?></div>
</section>
<?php endif; ?>
