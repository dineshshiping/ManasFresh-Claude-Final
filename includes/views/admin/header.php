<?php
/** @var string $title @var string $active @var array $admin @var array $flash */
use ManasFresh\Core\Config;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Settings;

$menu = [
    'dashboard' => ['admin/index.php', 'Dashboard', 'speedometer2'],
    'orders' => ['admin/orders.php', 'Orders', 'bag-check'],
    'products' => ['admin/products.php', 'Products', 'box-seam'],
    'categories' => ['admin/categories.php', 'Categories', 'tags'],
    'users' => ['admin/users.php', 'Users', 'people'],
    'wallet' => ['admin/wallet-requests.php', 'Wallet requests', 'wallet2'],
    'shipping' => ['admin/shipping.php', 'Shipping zones & rates', 'truck'],
    'pincodes' => ['admin/pincodes.php', 'Pincodes', 'geo-alt'],
    'blog' => ['admin/blog.php', 'Blog', 'journal-text'],
    'slides' => ['admin/slides.php', 'Hero slides', 'images'],
    'settings' => ['admin/settings.php', 'Settings', 'gear'],
    'audit' => ['admin/audit-logs.php', 'Audit log', 'clipboard-data'],
    'maintenance' => ['admin/maintenance.php', 'Maintenance', 'tools'],
];
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($title) ?> · Admin · <?= e(Settings::get('site_name', 'ManasFresh')) ?></title>
<meta name="mf-base-url" content="<?= e(Config::baseUrl()) ?>">
<link rel="icon" href="<?= e(asset('img/favicon.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= e(asset('vendor/bootstrap/css/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/admin.css')) ?>">
</head>
<body class="admin">
<a class="visually-hidden-focusable skip-link" href="#main">Skip to content</a>
<?php if ($admin): ?>
<nav class="navbar navbar-dark bg-dark d-lg-none px-3"><span class="navbar-brand">Admin</span>
  <button class="navbar-toggler" type="button" data-bs-toggle="offcanvas" data-bs-target="#sidebar" aria-controls="sidebar" aria-label="Open menu"><span class="navbar-toggler-icon"></span></button></nav>
<div class="d-flex">
  <aside class="offcanvas-lg offcanvas-start bg-dark text-white admin-sidebar" tabindex="-1" id="sidebar" aria-label="Admin navigation">
    <div class="offcanvas-header"><span class="fw-bold">Admin</span><button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas" data-bs-target="#sidebar" aria-label="Close"></button></div>
    <div class="offcanvas-body d-flex flex-column p-0">
      <div class="p-3 border-bottom border-secondary"><div class="fw-bold"><img src="<?= e(asset('img/logo.svg')) ?>" alt="" width="24" height="24"> <?= e(Settings::get('site_name', 'ManasFresh')) ?></div><div class="small text-white-50"><?= e($admin['name'] ?? '') ?></div></div>
      <ul class="nav nav-pills flex-column p-2">
        <?php foreach ($menu as $key => [$href, $label, $icon]): ?>
          <li class="nav-item"><a class="nav-link text-white<?= $active === $key ? ' active' : '' ?>" href="<?= e(url($href)) ?>"<?= $active === $key ? ' aria-current="page"' : '' ?>><i class="bi bi-<?= $icon ?>" aria-hidden="true"></i> <?= e($label) ?></a></li>
        <?php endforeach; ?>
      </ul>
      <div class="mt-auto p-3 border-top border-secondary">
        <a class="btn btn-outline-light btn-sm w-100 mb-2" href="<?= e(url()) ?>" target="_blank" rel="noopener">View store</a>
        <form method="post" action="<?= e(url('admin/logout.php')) ?>"><?= Csrf::field() ?><button class="btn btn-light btn-sm w-100" type="submit">Sign out</button></form>
      </div>
    </div>
  </aside>
  <main id="main" class="flex-grow-1 p-3 p-lg-4 admin-main" tabindex="-1">
<?php else: ?>
<main id="main" class="container py-5" tabindex="-1">
<?php endif; ?>
<?php if (Settings::bool('maintenance_mode') && $admin): ?><div class="alert alert-warning py-2 small">Maintenance mode is ON — customers see the maintenance page and customer API calls return 503.</div><?php endif; ?>
<?php foreach ($flash as $f): ?>
  <div class="alert alert-<?= e($f['type']) ?> alert-dismissible fade show" role="<?= $f['type'] === 'danger' ? 'alert' : 'status' ?>"><?= e($f['message']) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
<?php endforeach; ?>
