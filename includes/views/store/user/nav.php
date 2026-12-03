<?php $current = $page ?? ''; ?>
<nav class="list-group account-nav" aria-label="Account">
  <?php foreach (['profile' => ['user/profile.php', 'Profile', 'person'], 'orders' => ['user/orders.php', 'Orders', 'bag'], 'addresses' => ['user/addresses.php', 'Addresses', 'geo-alt'], 'wallet' => ['user/wallet.php', 'Wallet', 'wallet2']] as $k => [$href, $label, $icon]): ?>
    <a class="list-group-item list-group-item-action<?= $current === $k ? ' active' : '' ?>" href="<?= e(url($href)) ?>"<?= $current === $k ? ' aria-current="page"' : '' ?>><i class="bi bi-<?= $icon ?>" aria-hidden="true"></i> <?= $label ?></a>
  <?php endforeach; ?>
</nav>
