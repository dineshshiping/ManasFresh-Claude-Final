<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Url;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\AdminAuth;

AdminPage::start(false);
if (AdminAuth::current() !== null) {
    Url::redirect('admin/index.php');
}
$error = null;
$next = is_string($_GET['next'] ?? null) && str_starts_with($_GET['next'], 'admin/') ? $_GET['next'] : 'admin/index.php';
if (AdminPage::isPost()) {
    try {
        Csrf::require();
        $admin = AdminAuth::attempt((string) AdminPage::post('email', ''), (string) ($_POST['password'] ?? ''));
        AdminAuth::login($admin);
        Url::redirect($next);
    } catch (ApiException $e) {
        http_response_code($e->status);
        $error = $e->getMessage();
    }
}
AdminPage::header('Sign in');
?>
<div class="mx-auto admin-login">
  <div class="text-center mb-4"><img src="<?= e(asset('img/logo.svg')) ?>" alt="" width="56" height="56"><h1 class="h4 mt-2">Admin sign in</h1></div>
  <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form method="post" class="card card-body" novalidate>
    <?= Csrf::field() ?>
    <div class="mb-3"><label class="form-label" for="email">Email</label><input class="form-control" id="email" name="email" type="email" autocomplete="username" required value="<?= e(AdminPage::post('email', '')) ?>"></div>
    <div class="mb-3"><label class="form-label" for="password">Password</label><input class="form-control" id="password" name="password" type="password" autocomplete="current-password" required></div>
    <button class="btn btn-success w-100" type="submit">Sign in</button>
  </form>
</div>
<?php AdminPage::footer();
