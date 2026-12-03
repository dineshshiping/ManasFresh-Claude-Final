<?php

declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Http\AdminPage;
use ManasFresh\Services\AuditLogger;
use ManasFresh\Services\ProofAccessService;
use ManasFresh\Services\UploadService;

// Admin-only download of a private payment proof (attachment, nosniff, sandbox CSP). Access is audited.
$admin = AdminPage::start();
$type = is_string($_GET['type'] ?? null) ? $_GET['type'] : '';
$id = (int) AdminPage::intParam('id');
try {
    $proof = ProofAccessService::forAdmin($type, $id);
} catch (ApiException) {
    http_response_code(404);
    exit('Not found.');
}
AuditLogger::log($admin, 'payment.proof_viewed', $type === 'wallet' ? 'wallet_request' : 'order', $id);
UploadService::sendProof($proof['path'], $proof['name']);
