<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;
use ManasFresh\Services\AddressService;

// GET → list; POST {fields} → create; PATCH ?id= {fields|is_default} → update/default; DELETE ?id= → delete.
Api::run(['GET', 'POST', 'PATCH', 'DELETE'], Auth::USER, static function (ApiContext $ctx): ApiResult {
    $uid = $ctx->userId();
    switch ($ctx->method) {
        case 'POST':
            Api::allowQuery($ctx->query, []);
            return new ApiResult(AddressService::create($uid, $ctx->body), 'Address saved.', 201);
        case 'PATCH':
            Api::allowQuery($ctx->query, ['id']);
            return new ApiResult(AddressService::update($uid, $ctx->queryId(), $ctx->body), 'Address updated.');
        case 'DELETE':
            Api::allowQuery($ctx->query, ['id']);
            AddressService::delete($uid, $ctx->queryId());
            return new ApiResult(['deleted' => true, 'items' => AddressService::list($uid)], 'Address deleted.');
        default:
            Api::allowQuery($ctx->query, []);
            return new ApiResult(['items' => AddressService::list($uid)]);
    }
});
