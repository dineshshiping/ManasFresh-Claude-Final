<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Auth;
use ManasFresh\Core\Config;
use ManasFresh\Core\SecurityHeaders;
use ManasFresh\Http\Page;
use ManasFresh\Services\ProofAccessService;
use ManasFresh\Services\UploadService;

// Authenticated, ownership-checked download of the customer's own payment proof (attachment + nosniff).
if (!Config::isInstalled()) {
    http_response_code(404);
    exit;
}
SecurityHeaders::send();
$user = Auth::sessionCustomer();
if ($user === null) {
    http_response_code(401);
    exit('Sign in required.');
}
try {
    $proof = ProofAccessService::forCustomer(is_string($_GET['type'] ?? null) ? $_GET['type'] : 'order', Page::idParam(), (int) $user['id']);
} catch (ApiException) {
    http_response_code(404);
    exit('Not found.');
}
UploadService::sendProof($proof['path'], $proof['name']);
