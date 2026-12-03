<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Core\Settings;
use ManasFresh\Core\Url;
use ManasFresh\Http\Page;

Page::start(['firebase' => true]);
$next = Url::safeRedirect(is_string($_GET['next'] ?? null) ? $_GET['next'] : '', 'user/profile.php');
if (Page::$customer !== null) {
    header('Location: ' . $next, true, 303);
    exit;
}
Page::render('store/login', [
    'title' => 'Sign in', 'page' => 'login', 'next' => $next,
    'otpMode' => Settings::get('otp_mode', 'disabled'),
    'firebaseConfig' => [
        'apiKey' => Settings::get('firebase_web_api_key', ''), 'authDomain' => Settings::get('firebase_auth_domain', ''),
        'projectId' => Settings::get('firebase_project_id', ''), 'appId' => Settings::get('firebase_app_id', ''),
    ],
]);
