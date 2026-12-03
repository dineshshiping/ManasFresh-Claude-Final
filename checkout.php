<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Http\Page;

// Quote and order placement go through api/checkout/* (server recalculates everything).
Page::start(['auth' => true]);
Page::render('store/checkout', ['title' => 'Checkout', 'nav' => 'cart', 'page' => 'checkout']);
