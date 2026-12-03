<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Http\Page;
use ManasFresh\Services\CatalogService;

Page::start();
$slug = $_GET['slug'] ?? null;
$row = null;
if (is_string($slug) && preg_match('/^[a-z0-9-]{1,190}$/', $slug)) {
    $row = CatalogService::activeProductBySlug($slug);
} elseif (isset($_GET['id'])) {
    $row = CatalogService::activeProduct(Page::idParam());
}
if ($row === null) {
    Page::notFound('This product is not available.');
}
CatalogService::incrementViews((int) $row['id']);
$p = CatalogService::presentProduct($row, true);
Page::render('store/product', [
    'title' => $p['name'], 'nav' => 'products', 'page' => 'product', 'p' => $p,
    'description' => $p['short_description'] ?: null, 'canonical' => url('product.php', ['slug' => $p['slug']]),
]);
