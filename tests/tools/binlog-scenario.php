<?php

declare(strict_types=1);

// CI scenario: MySQL with binary logging and a DB user without SUPER (typical shared hosting).
// Expected: either the install succeeds outright, or it stops at the trigger step with an
// actionable message, records the failure, and resumes cleanly once the server is fixed.
// Uses MF_TEST_DB_* (restricted user from tests/tools/ci-db.sh); root password ci_root_pw is used
// only to apply the operator fix.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/includes/bootstrap.php';
restore_exception_handler();

use ManasFresh\Core\Database;
use ManasFresh\Install\MigrationException;
use ManasFresh\Install\Migrator;
use ManasFresh\Tests\Support\TestDb;

$check = static function (bool $ok, string $what): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) {
        exit(1);
    }
};

$db = TestDb::createEmpty('mf_test_binlog');
TestDb::privateDir('mf_test_binlog');
$pdo = Database::connect($db);
echo 'Server: ', $pdo->query('SELECT VERSION()')->fetchColumn(), ', log_bin=', $pdo->query('SELECT @@log_bin')->fetchColumn(),
    ', trust_creators=', $pdo->query('SELECT @@log_bin_trust_function_creators')->fetchColumn(), ', user=', $db['user'], "\n";

$m = new Migrator($pdo, MF_ROOT . '/database');
try {
    $m->install();
    $check($m->inspect()['state'] === 'installed', 'install succeeded without SUPER (server does not require it)');
    exit(0);
} catch (MigrationException $e) {
    echo 'Installer stopped: ', $e->getMessage(), "\n";
    $check(str_contains($e->getMessage(), 'trigger'), 'failure names the trigger step');
    $check(str_contains($e->getMessage(), 'log_bin_trust_function_creators'), 'message tells the operator what to change');
    $check(!str_contains($e->getMessage(), (string) $db['pass']), 'message does not leak the DB password');
}
$state = $m->inspect();
$check($state['state'] === 'partial', 'database is reported as partial');
$check(($state['migrations']['0001_base_schema']['status'] ?? '') === 'failed', 'schema_migrations records the failed step');

// Operator fix, then resume with the same restricted user.
$root = Database::connect(['host' => $db['host'], 'port' => $db['port'], 'user' => 'root', 'pass' => 'ci_root_pw'], false);
$root->exec('SET GLOBAL log_bin_trust_function_creators = 1');
$pdo2 = Database::connect($db);
$m2 = new Migrator($pdo2, MF_ROOT . '/database');
$log = $m2->install();
$check(count(array_filter($log, static fn ($l) => str_contains($l, 'already exists — skipped'))) > 0, 'resume skipped completed steps');
$check($m2->inspect()['state'] === 'installed', 'resume completed the installation');
foreach (Migrator::REQUIRED_TRIGGERS as $t) {
    $check($m2->triggerExists($t), "trigger $t exists");
}
