<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\InvoiceService;

AdminPage::start();
try {
    InvoiceService::render(InvoiceService::forAdmin((int) AdminPage::intParam('id')));
} catch (ApiException $e) {
    http_response_code($e->status);
    AdminPage::header('Invoice', 'orders');
    echo '<div class="alert alert-warning">' . e($e->getMessage()) . '</div>';
    AdminPage::footer();
}
