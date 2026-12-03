<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Url;
use ManasFresh\Http\Page;
use ManasFresh\Services\GstCalculator;

Page::start(['auth' => true]);
$next = is_string($_GET['next'] ?? null) ? Url::safeRedirect($_GET['next'], 'user/addresses.php') : null;
Page::render('store/user/addresses', ['title' => 'My addresses', 'page' => 'addresses', 'states' => GstCalculator::INDIAN_STATES, 'next' => $next]);
