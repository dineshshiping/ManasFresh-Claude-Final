<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Http\Page;

Page::start(['auth' => true]);
Page::render('store/user/payment-proof', ['title' => 'Upload payment proof', 'page' => 'payment-proof', 'orderId' => Page::idParam('order_id')]);
