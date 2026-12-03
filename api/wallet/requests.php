<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Auth;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\UploadService;
use ManasFresh\Services\WalletService;

// POST multipart: amount, reference_note?, file + Idempotency-Key → pending recharge request.
Api::run(['POST'], Auth::USER, static function (ApiContext $ctx): ApiResult {
    $d = Validator::make($ctx->body)->only(['amount', 'reference_note', '_csrf'])
        ->string('amount', true, 15, 1, null, 'Amount')
        ->string('reference_note', false, 255, 0, null, 'Reference')
        ->validated();
    $paise = WalletService::validateRechargeAmount($d['amount']);
    $file = UploadService::fromFiles('file');
    if ($file === null) {
        throw ApiException::validation(['file' => 'Upload a screenshot of your payment.']);
    }
    $path = UploadService::storeProof($file);
    try {
        $req = WalletService::createRequest($ctx->userId(), $paise, $d['reference_note'], $path, (string) $ctx->idempotencyKeyHash);
    } catch (\Throwable $e) {
        UploadService::deleteProof($path);
        throw $e;
    }
    return new ApiResult(WalletService::presentRequest($req), 'Recharge request submitted for review.', 201, 'wallet_request', $req['id']);
}, ['multipart' => true, 'idempotent' => 'wallet_request']);
