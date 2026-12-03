<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Http\Page;

Page::start(['auth' => true]);
Page::render('store/user/order', ['title' => 'Order details', 'page' => 'order', 'orderId' => Page::idParam()]);
