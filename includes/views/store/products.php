<?php /** @var array $result @var array $filters @var array $categories @var ?array $errors @var ?array $currentCategory */ ?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
  <div>
    <h1 class="h3 mb-0"><?= e($currentCategory['name'] ?? ($filters['q'] ? 'Search results' : 'All products')) ?></h1>
    <?php if (!$errors): ?><p class="text-muted small mb-0"><?= (int) $result['total'] ?> product<?= $result['total'] === 1 ? '' : 's' ?><?= $filters['q'] ? ' for “' . e($filters['q']) . '”' : '' ?></p><?php endif; ?>
  </div>
</div>
<form class="row g-2 align-items-end mb-4 filter-bar" method="get" action="<?= e(url('products.php')) ?>" aria-label="Filter products">
  <div class="col-12 col-md-3">
    <label class="form-label small" for="fq">Search</label>
    <input class="form-control" id="fq" type="search" name="q" maxlength="100" value="<?= e($filters['q'] ?? '') ?>">
  </div>
  <div class="col-6 col-md-2">
    <label class="form-label small" for="fcat">Category</label>
    <select class="form-select" id="fcat" name="category">
      <option value="">All</option>
      <?php foreach ($categories as $c): ?><option value="<?= e($c['slug']) ?>"<?= ($filters['category'] ?? '') === $c['slug'] ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
    </select>
  </div>
  <div class="col-3 col-md-1"><label class="form-label small" for="fmin">Min ₹</label><input class="form-control" id="fmin" name="min_price" inputmode="decimal" value="<?= e($filters['min_price'] ?? '') ?>"></div>
  <div class="col-3 col-md-1"><label class="form-label small" for="fmax">Max ₹</label><input class="form-control" id="fmax" name="max_price" inputmode="decimal" value="<?= e($filters['max_price'] ?? '') ?>"></div>
  <div class="col-6 col-md-2">
    <label class="form-label small" for="fsort">Sort by</label>
    <select class="form-select" id="fsort" name="sort">
      <?php foreach (['newest' => 'Newest', 'price_asc' => 'Price: low to high', 'price_desc' => 'Price: high to low', 'name_asc' => 'Name A–Z', 'popular' => 'Popular'] as $k => $label): ?>
        <option value="<?= $k ?>"<?= ($filters['sort'] ?? 'newest') === $k ? ' selected' : '' ?>><?= $label ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="col-6 col-md-2 form-check ms-2">
    <input class="form-check-input" type="checkbox" id="fstock" name="in_stock" value="1"<?= !empty($filters['in_stock']) ? ' checked' : '' ?>>
    <label class="form-check-label small" for="fstock">In stock only</label>
  </div>
  <div class="col-12 col-md-1"><button class="btn btn-brand w-100" type="submit">Apply</button></div>
</form>
<?php if ($errors): ?>
  <div class="alert alert-warning" role="alert">
    <p class="mb-1 fw-semibold">Some filters are not valid:</p>
    <ul class="mb-0"><?php foreach ($errors as $f => $m): ?><li><?= e($f) ?>: <?= e($m) ?></li><?php endforeach; ?></ul>
  </div>
<?php elseif ($result['items']): ?>
  <div class="row row-cols-2 row-cols-md-3 row-cols-lg-4 g-3">
    <?php foreach ($result['items'] as $p) { require __DIR__ . '/partials/product-card.php'; } ?>
  </div>
  <?php if ($result['total_pages'] > 1): ?>
  <nav class="mt-4" aria-label="Product pages"><ul class="pagination justify-content-center flex-wrap">
    <?php for ($i = 1; $i <= $result['total_pages']; $i++): $q = array_filter($filters, static fn ($v) => $v !== null && $v !== false && $v !== '') + []; $q['page'] = $i; unset($q['page_size']); if (isset($q['in_stock'])) { $q['in_stock'] = '1'; } if (isset($q['featured'])) { $q['featured'] = '1'; } ?>
      <li class="page-item<?= $i === $result['page'] ? ' active' : '' ?>"><a class="page-link" href="<?= e(url('products.php', $q)) ?>"<?= $i === $result['page'] ? ' aria-current="page"' : '' ?>><?= $i ?></a></li>
    <?php endfor; ?>
  </ul></nav>
  <?php endif; ?>
<?php else: ?>
  <div class="empty-state"><i class="bi bi-search fs-2 d-block mb-2" aria-hidden="true"></i>No products match your filters. <a href="<?= e(url('products.php')) ?>">Clear filters</a></div>
<?php endif; ?>
