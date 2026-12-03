<?php /** @var array $about */ ?>
<div class="mx-auto blog-article">
  <h1 class="h2 mb-4"><?= e($about['title']) ?></h1>
  <div class="rich-content mb-4"><?= $about['content_html'] /* sanitized by HtmlSanitizer */ ?></div>
  <?php if ($about['site_email'] || $about['site_phone'] || $about['site_address']): ?>
  <h2 class="h5">Contact</h2>
  <ul class="list-unstyled">
    <?php if ($about['site_email']): ?><li><i class="bi bi-envelope" aria-hidden="true"></i> <a href="mailto:<?= e($about['site_email']) ?>"><?= e($about['site_email']) ?></a></li><?php endif; ?>
    <?php if ($about['site_phone']): ?><li><i class="bi bi-telephone" aria-hidden="true"></i> <a href="tel:<?= e($about['site_phone']) ?>"><?= e($about['site_phone']) ?></a></li><?php endif; ?>
    <?php if ($about['site_address']): ?><li><i class="bi bi-geo-alt" aria-hidden="true"></i> <?= e($about['site_address']) ?></li><?php endif; ?>
  </ul>
  <?php endif; ?>
</div>
