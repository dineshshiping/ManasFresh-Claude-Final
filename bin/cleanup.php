<?php

declare(strict_types=1);

/**
 * Retention cleanup. Schedule daily, e.g.:  15 3 * * *  php /path/to/manasfresh/bin/cleanup.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/includes/bootstrap.php';

foreach (ManasFresh\Services\CleanupService::run() as $k => $v) {
    echo str_pad($k, 28), $v, "\n";
}
