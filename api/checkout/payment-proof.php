<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Auth;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\OrderService;
use ManasFresh\Services\UploadService;

// POST multipart: order_id, file (JPEG/PNG/WebP ≤5 MB), bank_reference?
Api::run(['POST'], Auth::USER, static function (ApiContext $ctx): ApiResult {
    $d = Validator::make($ctx->body)->only(['order_id', 'bank_reference', '_csrf'])
        ->int('order_id', true, 1, PHP_INT_MAX, 'Order')
        ->string('bank_reference', false, 150, 0, '/^[A-Za-z0-9 \/._-]+$/', 'Reference')
        ->validated();
    $userId = $ctx->userId();
    OrderService::ownedOrder($d['order_id'], $userId); // 404 before touching the upload
    $file = UploadService::fromFiles('file');
    if ($file === null) {
        throw ApiException::validation(['file' => 'Choose a screenshot or photo of the payment.']);
    }
    $path = UploadService::storeProof($file);
    try {
        $order = OrderService::attachProof($userId, $d['order_id'], $path, $d['bank_reference']);
    } catch (\Throwable $e) {
        UploadService::deleteProof($path);
        throw $e;
    }
    return new ApiResult($order, 'Payment proof uploaded. We will confirm it shortly.');
}, ['multipart' => true]);
