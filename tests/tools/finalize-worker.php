<?php

declare(strict_types=1);

// Concurrency worker for the install-lock race: prints "completed" or "lost".
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/includes/bootstrap.php';
restore_exception_handler();

$startAt = isset($argv[1]) ? (float) $argv[1] : 0.0;
while ($startAt > 0 && microtime(true) < $startAt) {
    usleep(200);
}
$pdo = ManasFresh\Core\Database::pdo();
echo ManasFresh\Install\Installer::finalize($pdo, hash('sha256', 'race-token'), false) ? 'completed' : 'lost';
