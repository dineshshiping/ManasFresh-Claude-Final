<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Http\Page;

// Cart data is loaded and changed through the JSON API (assets/js/store.js → api/cart/*).
Page::start();
Page::render('store/cart', ['title' => 'Your cart', 'nav' => 'cart', 'page' => 'cart']);
