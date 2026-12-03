<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Validator;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\CartService;

// DELETE ?product_id=  (a JSON body {product_id} is also accepted)
Api::run(['DELETE'], Auth::USER, static function (ApiContext $ctx): ApiResult {
    Api::allowQuery($ctx->query, ['product_id']);
    $input = $ctx->body + $ctx->query;
    $d = Validator::make($input)->only(['product_id'])->int('product_id', true, 1, PHP_INT_MAX, 'Product')->validated();
    return new ApiResult(CartService::remove($ctx->userId(), $d['product_id']), 'Removed from cart.');
});
