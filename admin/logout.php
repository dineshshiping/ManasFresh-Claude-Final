<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Url;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\AdminAuth;

AdminPage::start(); // requires auth and validates CSRF on POST
if (!AdminPage::isPost()) {
    http_response_code(405);
    header('Allow: POST');
    exit('Use the Sign out button.');
}
AdminAuth::logout();
Url::redirect('admin/login.php');
