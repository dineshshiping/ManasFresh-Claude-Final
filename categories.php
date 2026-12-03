<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Http\Page;
use ManasFresh\Services\CatalogService;

Page::start();
Page::render('store/categories', [
    'title' => 'Categories', 'nav' => 'categories', 'page' => 'categories', 'canonical' => url('categories.php'),
    'categories' => CatalogService::activeCategories(),
]);
