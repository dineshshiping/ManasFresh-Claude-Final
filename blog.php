<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Http\Page;
use ManasFresh\Services\ContentService;

Page::start();
$slug = $_GET['slug'] ?? null;
$row = (is_string($slug) && preg_match('/^[a-z0-9-]{1,190}$/', $slug)) ? ContentService::publishedBlog($slug) : (isset($_GET['id']) ? ContentService::publishedBlog(Page::idParam()) : null);
if ($row === null) {
    Page::notFound('This article is not available.');
}
$post = ContentService::presentBlog($row, true);
Page::render('store/blog', ['title' => $post['title'], 'nav' => 'blog', 'page' => 'blog', 'post' => $post, 'description' => $post['excerpt'], 'canonical' => url('blog.php', ['slug' => $post['slug']])]);
