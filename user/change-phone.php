<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Settings;
use ManasFresh\Http\Page;

Page::start(['auth' => true, 'firebase' => true]);
Page::render('store/user/change-phone', [
    'title' => 'Change phone number', 'page' => 'change-phone', 'otpMode' => Settings::get('otp_mode', 'disabled'),
    'firebaseConfig' => [
        'apiKey' => Settings::get('firebase_web_api_key', ''), 'authDomain' => Settings::get('firebase_auth_domain', ''),
        'projectId' => Settings::get('firebase_project_id', ''), 'appId' => Settings::get('firebase_app_id', ''),
    ],
]);
