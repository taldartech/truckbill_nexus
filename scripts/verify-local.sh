#!/usr/bin/env bash
# Concurrent local verification for TruckBill Nexus.
# Independent groups write separate logs and exit codes. A killed or timed-out
# command is a failure. This script never targets the developer database `nexus`.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

PHP_BIN="${PHP_BIN:-/opt/homebrew/opt/php@8.5/bin/php}"
if [[ -x "$PHP_BIN" ]]; then
  export PATH="$(dirname "$PHP_BIN"):$PATH"
fi

LOG_DIR="${VERIFY_LOG_DIR:-$ROOT/storage/logs/verify-local}"
mkdir -p "$LOG_DIR"

cpu_count() {
  if command -v sysctl >/dev/null 2>&1; then
    sysctl -n hw.ncpu
  else
    nproc
  fi
}

memory_gb() {
  if command -v sysctl >/dev/null 2>&1 && sysctl -n hw.memsize >/dev/null 2>&1; then
    echo $(( $(sysctl -n hw.memsize) / 1024 / 1024 / 1024 ))
  else
    awk '/MemTotal/ { printf "%d", $2 / 1024 / 1024 }' /proc/meminfo
  fi
}

CPUS="$(cpu_count)"
MEM_GB="$(memory_gb)"

# Leave headroom when several groups share the machine. Pest auto-detects
# processes when it is the only heavy group.
pest_processes() {
  local reserved="$1"
  local available=$(( CPUS - reserved ))
  if (( MEM_GB <= 8 && available > 4 )); then
    available=4
  fi
  if (( available < 2 )); then
    available=2
  fi
  echo "$available"
}

run_with_timeout() {
  local seconds="$1"
  shift
  "$@" &
  local pid=$!
  local elapsed=0
  while kill -0 "$pid" 2>/dev/null; do
    if (( elapsed >= seconds )); then
      kill "$pid" 2>/dev/null || true
      wait "$pid" 2>/dev/null || true
      return 124
    fi
    sleep 1
    elapsed=$((elapsed + 1))
  done
  wait "$pid"
}

run_group() {
  local name="$1"
  local timeout_seconds="$2"
  shift 2
  local log="$LOG_DIR/${name}.log"
  local code_file="$LOG_DIR/${name}.exit"
  local started
  started="$(date +%s)"
  echo "START $name"
  set +e
  run_with_timeout "$timeout_seconds" "$@" >"$log" 2>&1
  local code=$?
  set -e
  local ended
  ended="$(date +%s)"
  printf '%s\n' "$code" >"$code_file"
  printf '%s\n' "$((ended - started))" >"$LOG_DIR/${name}.seconds"
  if [[ "$code" -eq 0 ]]; then
    echo "PASS $name ($((ended - started))s)"
  else
    echo "FAIL $name exit=$code ($((ended - started))s) log=$log"
  fi
  return 0
}

wait_groups() {
  local failed=0
  local name
  for name in "$@"; do
    local code
    code="$(cat "$LOG_DIR/${name}.exit")"
    if [[ "$code" != "0" ]]; then
      failed=1
    fi
  done
  return "$failed"
}

phase_quality() {
  php artisan wayfinder:generate --with-form --no-interaction >/dev/null
  run_group composer-validate 300 composer validate --strict &
  run_group pint 600 vendor/bin/pint --test &
  run_group phpstan 900 vendor/bin/phpstan analyse --memory-limit=1G --no-interaction &
  run_group frontend-check 600 npm run check &
  run_group frontend-types 600 npm run types:check &
  run_group composer-audit 300 composer audit &
  run_group composer-audit-no-dev 300 composer audit --no-dev &
  run_group npm-audit 300 npm audit --audit-level=high &
  wait
  wait_groups composer-validate pint phpstan frontend-check frontend-types composer-audit composer-audit-no-dev npm-audit
}

phase_build_and_databases() {
  local processes
  processes="$(pest_processes 2)"
  run_group frontend-build 600 npm run build &
  run_group pest-pgsql 2400 env -u DB_DATABASE -u DB_PORT -u DB_CONNECTION -u DB_HOST NEXUS_TEST_DB_PORT=5433 php artisan test --parallel --processes="$processes" --exclude-group=concurrency --compact &
  run_group mysql-compat 1800 bash -lc '
    export APP_ENV=testing
    export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=nexus_mysql_test DB_USERNAME=nexus_user DB_PASSWORD=secret
    export CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array
    php artisan test --parallel --exclude-group=concurrency --compact \
      tests/Feature/DatabaseDialectCompatibilityTest.php \
      tests/Feature/Phase3/TransporterTdsCalculationTest.php \
      tests/Feature/TaxMasterTest.php \
      tests/Feature/Phase4/PartyRoleAttributesTest.php \
      tests/Feature/Financial/FinancialInvariantsTest.php \
      tests/Feature/Financial/FinancialIntegrityAuditRegressionTest.php
  ' &
  wait
  wait_groups frontend-build pest-pgsql mysql-compat
}

phase_backend_remainder() {
  run_group pest-concurrency 900 env -u DB_DATABASE -u DB_PORT -u DB_CONNECTION -u DB_HOST NEXUS_TEST_DB_PORT=5433 php artisan test --group=concurrency --compact &
  run_group mysql-concurrency 900 bash -lc '
    export APP_ENV=testing
    export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=nexus_mysql_test DB_USERNAME=nexus_user DB_PASSWORD=secret
    php artisan test --group=concurrency --compact
  ' &
  wait
  wait_groups pest-concurrency mysql-concurrency
}

echo "CPUs=$CPUS memory_gb=$MEM_GB logs=$LOG_DIR"
phase_quality
phase_build_and_databases
phase_backend_remainder
echo "Local verification groups finished. See $LOG_DIR"
