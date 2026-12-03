<?php /** @var array $post */ ?>
<article class="mx-auto blog-article">
  <nav aria-label="breadcrumb"><ol class="breadcrumb small"><li class="breadcrumb-item"><a href="<?= e(url('blogs.php')) ?>">Blog</a></li><li class="breadcrumb-item active" aria-current="page"><?= e($post['title']) ?></li></ol></nav>
  <h1 class="h2"><?= e($post['title']) ?></h1>
  <p class="text-muted small"><time datetime="<?= e($post['published_at']) ?>"><?= e(\ManasFresh\Core\Time::display(str_replace(['T', 'Z'], [' ', ''], (string) $post['published_at']), 'd M Y')) ?></time></p>
  <?php if ($post['image_url']): ?><img src="<?= e($post['image_url']) ?>" class="img-fluid rounded mb-4" alt=""><?php endif; ?>
  <div class="rich-content"><?= $post['content_html'] /* sanitized by HtmlSanitizer */ ?></div>
</article>
