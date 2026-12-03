<?php

declare(strict_types=1);

// Test bootstrap. Database tests need a MySQL/MariaDB server:
//   MF_TEST_DB_HOST (127.0.0.1) MF_TEST_DB_PORT (3306) MF_TEST_DB_USER (root) MF_TEST_DB_PASS ('')
// The test user must be able to CREATE/DROP databases named mf_test_*.
// HTTP tests additionally need MF_TEST_BASE_URL (see tests/tools/apache-harness.sh).

$artifacts = dirname(__DIR__) . '/tests/.artifacts';
if (!is_dir($artifacts)) {
    mkdir($artifacts, 0700, true);
}
if (getenv('MANASFRESH_PRIVATE_DIR') === false || getenv('MANASFRESH_PRIVATE_DIR') === '') {
    $priv = $artifacts . '/private-cli';
    @mkdir($priv, 0700, true);
    putenv('MANASFRESH_PRIVATE_DIR=' . $priv);
}
putenv('MANASFRESH_LOG_DIR=' . $artifacts . '/logs');

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/includes/bootstrap.php';
restore_exception_handler();
