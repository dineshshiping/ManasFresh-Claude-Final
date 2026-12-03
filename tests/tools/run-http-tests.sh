#!/usr/bin/env bash
# Starts the Apache harness, runs the HTTP test suite against it, then stops the harness.
# Requires MF_TEST_DB_* for the database and HTTPD_BIN/HTTPD_MODULES/PHP_FPM_BIN if not on PATH.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
export PORT="${PORT:-18090}"
export MANASFRESH_PRIVATE_DIR="$ROOT/tests/.artifacts/private-mf_test_http"
export MF_TEST_BASE_URL="http://127.0.0.1:$PORT"
mkdir -p "$MANASFRESH_PRIVATE_DIR"
"$ROOT/tests/tools/apache-harness.sh" start
trap '"$ROOT/tests/tools/apache-harness.sh" stop' EXIT
cd "$ROOT"
vendor/bin/phpunit --testsuite http "$@"
