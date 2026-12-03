<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Http\Page;
use ManasFresh\Services\CatalogService;

Page::start();
$query = array_filter($_GET, static fn ($v) => is_string($v) && $v !== '');
$errors = null;
$filters = ['q' => null, 'category' => null, 'min_price' => null, 'max_price' => null, 'sort' => 'newest', 'in_stock' => false, 'featured' => false];
$result = ['items' => [], 'total' => 0, 'page' => 1, 'total_pages' => 0];
try {
    $filters = CatalogService::parseListQuery($query);
    $filters['page_size'] = 24;
    $result = CatalogService::listProducts($filters);
} catch (ApiException $e) {
    http_response_code(422);
    $errors = $e->fieldErrors ?: ['query' => $e->getMessage()];
}
$current = isset($filters['category']) && $filters['category'] ? CatalogService::categoryBySlug($filters['category']) : null;
Page::render('store/products', [
    'title' => $current['name'] ?? 'Shop', 'nav' => 'products', 'page' => 'products',
    'canonical' => url('products.php', $current ? ['category' => $current['slug']] : []),
    'result' => $result, 'filters' => $filters, 'errors' => $errors,
    'categories' => CatalogService::activeCategories(), 'currentCategory' => $current,
]);
