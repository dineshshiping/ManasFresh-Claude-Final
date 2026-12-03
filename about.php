<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Http\Page;
use ManasFresh\Services\ContentService;

Page::start();
Page::render('store/about', ['title' => 'About us', 'nav' => 'about', 'page' => 'about', 'canonical' => url('about.php'), 'about' => ContentService::about()]);
