<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use ManasFresh\Core\SecurityHeaders;
use ManasFresh\Core\Settings;
use ManasFresh\Http\Page;

SecurityHeaders::send();
if (Settings::bool('maintenance_mode')) {
    http_response_code(503);
    header('Retry-After: 1800');
}
Page::render('store/maintenance', ['title' => 'Under maintenance', 'customer' => null]);
