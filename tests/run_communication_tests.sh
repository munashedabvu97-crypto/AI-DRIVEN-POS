#!/usr/bin/env bash
# Creates a disposable *_commtest database (structure copied from the live DB, NO data) for each
# test suite, runs the Communication Centre migrations + tests, then drops it. The live database is only read.
# Each run gets its own database name (process ID), so two runs at the same time cannot wipe each other's data.
set -euo pipefail
cd "$(dirname "$0")/.."
PHP=${PHP:-/c/laragon/bin/php/php-8.3.33-Win32-vs16-x64/php.exe}
MYSQL=${MYSQL:-/c/laragon/bin/mysql/mysql-8.4.3-winx64/bin/mysql.exe}
SRC=${DB_SOURCE:-inventory_db}
TEST=${TEST_DB:-inventory_run$$_commtest}
case "$TEST" in
  *_commtest) ;;
  *) echo "Refusing to run: TEST_DB must end in _commtest (got '$TEST')." >&2; exit 2 ;;
esac
M="$MYSQL -uroot -h127.0.0.1"
export DB_NAME=$TEST DB_HOST=127.0.0.1
trap '$M -e "DROP DATABASE IF EXISTS $TEST;" 2>/dev/null || true' EXIT

fresh_db() {
  $M -e "DROP DATABASE IF EXISTS $TEST; CREATE DATABASE $TEST CHARACTER SET utf8mb4;"
  for t in users categories suppliers products customers notifications user_permissions user_activity_log invoices business_adviser_profile; do
    $M -e "CREATE TABLE $TEST.$t LIKE $SRC.$t;" 2>/dev/null || true
  done
  "$PHP" database/migrations/20261113_communication_centre.php > /dev/null
  "$PHP" database/migrations/20261117_ai_customer_assistant.php > /dev/null
}

STATUS=0
for suite in tests/communication_selftest.php tests/ai_assistant_selftest.php; do
  echo "######## $suite"
  fresh_db
  set +e
  "$PHP" "$suite"
  [ $? -eq 0 ] || STATUS=1
  set -e
done
exit $STATUS
