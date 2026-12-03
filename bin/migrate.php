<?php

declare(strict_types=1);

/**
 * Applies pending versioned migrations to an installed database (never runs seed.sql or reset.sql).
 *   php bin/migrate.php            # apply pending
 *   php bin/migrate.php --status   # list migrations
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/includes/bootstrap.php';

use ManasFresh\Core\Database;
use ManasFresh\Install\MigrationException;
use ManasFresh\Install\Migrator;

$m = new Migrator(Database::pdo(), MF_ROOT . '/database');
if (in_array('--status', $argv, true)) {
    $rows = $m->migrationRows();
    foreach (array_merge([Migrator::SCHEMA_ID => '', Migrator::SEED_ID => ''], $m->availableMigrations()) as $id => $_) {
        printf("%-50s %s\n", $id, $rows[$id]['status'] ?? 'pending');
    }
    exit(0);
}
try {
    foreach ($m->upgrade() as $line) {
        echo $line, "\n";
    }
    echo "Up to date.\n";
} catch (MigrationException $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
