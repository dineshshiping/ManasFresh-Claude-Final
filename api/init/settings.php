<?php

declare(strict_types=1);

require dirname(__DIR__) . '/_bootstrap.php';

use ManasFresh\Core\Auth;
use ManasFresh\Core\Config;
use ManasFresh\Core\Settings;
use ManasFresh\Http\Api;
use ManasFresh\Http\ApiContext;
use ManasFresh\Http\ApiResult;

// GET → explicit allowlist of safe public settings only (never generic rows). Reachable during maintenance.
Api::run(['GET'], Auth::PUBLIC, static function (ApiContext $ctx): ApiResult {
    Api::allowQuery($ctx->query, []);
    $s = Settings::publicSettings();
    $s['payment_methods'] = Settings::enabledPaymentMethods();
    $s['api_version'] = 1;
    $s['app_version'] = MF_VERSION;
    $s['environment'] = Config::env() === 'production' ? 'production' : Config::env();
    return new ApiResult($s);
}, ['maintenance_exempt' => true]);
