<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Http\Page;
use ManasFresh\Services\ContentService;

Page::start();
try {
    $f = ContentService::parseBlogQuery(array_filter($_GET, static fn ($v) => is_string($v) && $v !== ''));
} catch (ApiException) {
    $f = ['page' => 1, 'page_size' => 12, 'q' => null];
}
$f['page_size'] = 12;
Page::render('store/blogs', ['title' => 'Blog', 'nav' => 'blog', 'page' => 'blogs', 'canonical' => url('blogs.php'), 'result' => ContentService::publishedBlogs($f)]);
