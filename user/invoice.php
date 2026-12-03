<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Http\Page;
use ManasFresh\Services\InvoiceService;

// Documented server-rendered exception: the printable invoice/receipt is rendered by the shared
// InvoiceService (ownership enforced) so it prints identically for customers and admins.
Page::start(['auth' => true]);
try {
    $doc = InvoiceService::forCustomer(Page::idParam(), (int) Page::$customer['id']);
} catch (ApiException $e) {
    Page::apiError($e);
}
InvoiceService::render($doc);
