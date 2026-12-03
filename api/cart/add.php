<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\CartService;

// POST {product_id, quantity}
Api::run(['POST'], Auth::USER, static function (ApiContext $ctx): ApiResult {
    $d = Validator::make($ctx->body)->only(['product_id', 'quantity'])
        ->int('product_id', true, 1, PHP_INT_MAX, 'Product')
        ->int('quantity', false, 1, CartService::MAX_LINE_QUANTITY, 'Quantity')
        ->validated();
    return new ApiResult(CartService::add($ctx->userId(), $d['product_id'], $d['quantity'] ?? 1), 'Added to cart.');
});
