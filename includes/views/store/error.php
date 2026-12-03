<?php /** @var string $title @var string $message @var ?string $reference */ ?>
<div class="text-center py-5 mx-auto maintenance-box">
  <h1 class="h3"><?= e($title) ?></h1>
  <p class="text-muted"><?= e($message) ?></p>
  <?php if (!empty($reference)): ?><p class="small text-muted">Reference: <code><?= e($reference) ?></code></p><?php endif; ?>
  <a class="btn btn-brand" href="<?= e(url()) ?>">Go to home page</a>
</div>
