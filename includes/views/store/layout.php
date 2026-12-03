<?php
/** @var string $content @var string $siteName @var ?array $customer @var bool $firebase */
use ManasFresh\Core\Config;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Settings;

$pageTitle = isset($title) && $title !== '' ? $title . ' · ' . $siteName : $siteName . ' · ' . (Settings::get('site_tagline') ?: 'Organic store');
$metaDescription = $description ?? (Settings::get('site_tagline') ?: 'Organic products delivered to your door.');
$navActive = $nav ?? '';
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle) ?></title>
<meta name="description" content="<?= e($metaDescription) ?>">
<?php if (!empty($canonical)): ?><link rel="canonical" href="<?= e($canonical) ?>"><?php endif; ?>
<meta name="mf-base-url" content="<?= e(Config::baseUrl()) ?>">
<meta name="mf-csrf" content="<?= e(Csrf::token()) ?>">
<meta name="mf-authenticated" content="<?= $customer ? '1' : '0' ?>">
<link rel="icon" href="<?= e(asset('img/favicon.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= e(asset('vendor/bootstrap/css/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body data-page="<?= e($page ?? '') ?>">
<a class="visually-hidden-focusable skip-link" href="#main">Skip to content</a>
<header class="border-bottom bg-white sticky-top">
  <nav class="navbar navbar-expand-lg container" aria-label="Main navigation">
    <a class="navbar-brand d-flex align-items-center gap-2 fw-bold text-brand" href="<?= e(url()) ?>">
      <img src="<?= e(asset('img/logo.svg')) ?>" alt="" width="32" height="32"><?= e($siteName) ?>
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav" aria-controls="mainNav" aria-expanded="false" aria-label="Toggle navigation">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="mainNav">
      <ul class="navbar-nav me-auto">
        <li class="nav-item"><a class="nav-link<?= $navActive === 'home' ? ' active' : '' ?>" href="<?= e(url()) ?>"<?= $navActive === 'home' ? ' aria-current="page"' : '' ?>>Home</a></li>
        <li class="nav-item"><a class="nav-link<?= $navActive === 'categories' ? ' active' : '' ?>" href="<?= e(url('categories.php')) ?>">Categories</a></li>
        <li class="nav-item"><a class="nav-link<?= $navActive === 'products' ? ' active' : '' ?>" href="<?= e(url('products.php')) ?>">Shop</a></li>
        <li class="nav-item"><a class="nav-link<?= $navActive === 'blog' ? ' active' : '' ?>" href="<?= e(url('blogs.php')) ?>">Blog</a></li>
        <li class="nav-item"><a class="nav-link<?= $navActive === 'about' ? ' active' : '' ?>" href="<?= e(url('about.php')) ?>">About</a></li>
      </ul>
      <form class="d-flex me-lg-3 my-2 my-lg-0" role="search" action="<?= e(url('products.php')) ?>" method="get">
        <label class="visually-hidden" for="navSearch">Search products</label>
        <input class="form-control form-control-sm" id="navSearch" type="search" name="q" maxlength="100" placeholder="Search products" value="<?= e(is_string($_GET['q'] ?? null) ? $_GET['q'] : '') ?>">
      </form>
      <ul class="navbar-nav">
        <li class="nav-item"><a class="nav-link<?= $navActive === 'cart' ? ' active' : '' ?>" href="<?= e(url('cart.php')) ?>"><i class="bi bi-basket" aria-hidden="true"></i> Cart <span class="badge rounded-pill bg-brand" data-cart-count hidden>0</span></a></li>
        <?php if ($customer): ?>
        <li class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-person-circle" aria-hidden="true"></i> <?= e($customer['name'] ?: 'My account') ?></a>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><a class="dropdown-item" href="<?= e(url('user/profile.php')) ?>">Profile</a></li>
            <li><a class="dropdown-item" href="<?= e(url('user/orders.php')) ?>">Orders</a></li>
            <li><a class="dropdown-item" href="<?= e(url('user/addresses.php')) ?>">Addresses</a></li>
            <li><a class="dropdown-item" href="<?= e(url('user/wallet.php')) ?>">Wallet</a></li>
            <li><hr class="dropdown-divider"></li>
            <li><button class="dropdown-item" type="button" data-action="logout">Sign out</button></li>
          </ul>
        </li>
        <?php else: ?>
        <li class="nav-item"><a class="btn btn-brand btn-sm ms-lg-2" href="<?= e(url('login.php')) ?>">Sign in</a></li>
        <?php endif; ?>
      </ul>
    </div>
  </nav>
</header>
<div class="container mt-3" aria-live="polite" id="toastArea"></div>
<main id="main" class="container py-4" tabindex="-1">
<?= $content ?>
</main>
<footer class="border-top bg-light mt-5">
  <div class="container py-4 small text-muted d-flex flex-column flex-md-row justify-content-between gap-2">
    <div>&copy; <?= gmdate('Y') ?> <?= e($siteName) ?>. Prices include GST.</div>
    <div class="d-flex gap-3">
      <a href="<?= e(url('about.php')) ?>">About us</a>
      <a href="<?= e(url('blogs.php')) ?>">Blog</a>
      <?php if (Settings::get('site_email')): ?><a href="mailto:<?= e(Settings::get('site_email')) ?>"><?= e(Settings::get('site_email')) ?></a><?php endif; ?>
    </div>
  </div>
</footer>
<div class="modal fade" id="confirmModal" tabindex="-1" aria-labelledby="confirmModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <div class="modal-header"><h2 class="modal-title fs-5" id="confirmModalTitle">Please confirm</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body" id="confirmModalBody"></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-danger" id="confirmModalOk">Confirm</button></div>
  </div></div>
</div>
<script src="<?= e(asset('vendor/bootstrap/js/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(asset('js/api-client.js')) ?>"></script>
<script src="<?= e(asset('js/ui.js')) ?>"></script>
<?php if ($firebase): ?>
<script src="https://www.gstatic.com/firebasejs/10.14.1/firebase-app-compat.js" crossorigin="anonymous"></script>
<script src="https://www.gstatic.com/firebasejs/10.14.1/firebase-auth-compat.js" crossorigin="anonymous"></script>
<?php endif; ?>
<script src="<?= e(asset('js/store.js')) ?>"></script>
</body>
</html>
