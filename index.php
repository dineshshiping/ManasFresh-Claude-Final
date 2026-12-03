<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Http\Page;
use ManasFresh\Services\CatalogService;
use ManasFresh\Services\ContentService;

Page::start();
Page::render('store/home', [
    'title' => '',
    'nav' => 'home',
    'page' => 'home',
    'canonical' => url(),
    'slides' => ContentService::activeSlides(),
    'categories' => CatalogService::activeCategories(),
    'featured' => CatalogService::featured(8),
]);
