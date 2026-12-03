#!/usr/bin/env bash
# Starts a MySQL/MariaDB container for CI with configurable server conditions and prints the
# credentials the tests should use (as GITHUB_ENV lines when GITHUB_ENV is set).
#
# Env:
#   DB_IMAGE      e.g. mysql:8.4, mariadb:10.3
#   DB_ARGS       extra server flags, e.g. "--default-time-zone=+05:30 --sql-mode="
#   DB_USER_MODE  root | restricted   (restricted = privileges only on `mf_test_%` databases,
#                                      no SUPER — like a shared-hosting account)
set -euo pipefail
DB_IMAGE="${DB_IMAGE:?set DB_IMAGE}"
DB_ARGS="${DB_ARGS:-}"
DB_USER_MODE="${DB_USER_MODE:-root}"
ROOT_PW="ci_root_pw"

# shellcheck disable=SC2086
docker run -d --name mfdb -p 3306:3306 \
  -e MYSQL_ROOT_PASSWORD="$ROOT_PW" -e MARIADB_ROOT_PASSWORD="$ROOT_PW" \
  "$DB_IMAGE" $DB_ARGS >/dev/null

sql() {
  docker exec mfdb sh -c 'if command -v mariadb >/dev/null 2>&1; then c=mariadb; else c=mysql; fi; exec $c --protocol=tcp -h127.0.0.1 -uroot -p"$0" -e "$1"' "$ROOT_PW" "$1"
}

for i in $(seq 1 90); do
  if sql "SELECT 1" >/dev/null 2>&1; then break; fi
  if [ "$i" = 90 ]; then echo "Database did not become ready"; docker logs mfdb | tail -50; exit 1; fi
  sleep 2
done

echo "Server conditions:"
sql "SELECT VERSION() AS version, @@global.time_zone AS time_zone, @@global.sql_mode AS sql_mode, @@global.log_bin AS log_bin"

USER=root
PASS="$ROOT_PW"
if [ "$DB_USER_MODE" = "restricted" ]; then
  USER=mf_ci
  PASS=mf_ci_pw_123
  sql "CREATE USER 'mf_ci'@'%' IDENTIFIED BY '$PASS'; GRANT ALL PRIVILEGES ON \`mf\\_test\\_%\`.* TO 'mf_ci'@'%'; FLUSH PRIVILEGES;"
  echo "Using restricted user mf_ci (privileges only on mf_test_% databases)."
  sql "SHOW GRANTS FOR 'mf_ci'@'%'"
fi

out="MF_TEST_DB_HOST=127.0.0.1
MF_TEST_DB_PORT=3306
MF_TEST_DB_USER=$USER
MF_TEST_DB_PASS=$PASS"
if [ -n "${GITHUB_ENV:-}" ]; then echo "$out" >> "$GITHUB_ENV"; else echo "$out"; fi
