#!/usr/bin/env bash
set -euo pipefail

# Reusable Layer 3 Verification CLI template for Laravel apps.
# Adapt launch/seed/drive commands to your stack (Pest Browser, Playwright, Herd, Sail, or curl).

APP_URL="${VERIFY_APP_URL:-http://127.0.0.1:8099}"
ARTIFACT_DIR="${VERIFY_ARTIFACT_DIR:-storage/verify-artifacts}"
STATE_FILE="$(pwd)/storage/framework/verify-postgres.state"
PG_BIN="${ILMU360_PG19_BIN_DIR:-$(pg_config --bindir)}"
DB_NAME=ilmu360_verify
DB_PORT=5432

load_state() {
  [[ -f "$STATE_FILE" ]] || return 1
  STATE_DIR="$(cat "$STATE_FILE")"
  [[ "$STATE_DIR" =~ ^/tmp/ilmu360-verify\.[A-Za-z0-9]+$ && -d "$STATE_DIR" && -O "$STATE_DIR" && -f "$STATE_DIR/owned" ]] || return 1
  PID_FILE="$STATE_DIR/app.pid"
}

configure_environment() {
  export APP_ENV=testing DB_CONNECTION=pgsql DB_URL= DB_HOST="$STATE_DIR/socket" DB_PORT DB_DATABASE="$DB_NAME" DB_USERNAME=postgres DB_PASSWORD= DB_SSLMODE=disable
  export CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
  export APP_CONFIG_CACHE="$STATE_DIR/config.php" APP_ROUTES_CACHE="$STATE_DIR/routes.php" APP_EVENTS_CACHE="$STATE_DIR/events.php" APP_SERVICES_CACHE="$STATE_DIR/services.php" APP_PACKAGES_CACHE="$STATE_DIR/packages.php"
}

usage() {
  cat <<EOF
Usage: verify-app <command> [args]

Commands:
  launch            Migrate & seed disposable DB, boot app, wait until usable
  doctor            Read-only health check (process, HTTP 200, git rev, DB)
  http <M> <path>   Issue an HTTP request and emit JSON status + body snippet
  cache-check       Verify platform:cache, route:cache, config:cache cleanly, then clear
  cleanup           Stop only the server started by this CLI (preserves artifacts)
  --help            Show this message
EOF
}

cmd_launch() {
  mkdir -p "$ARTIFACT_DIR" "$(dirname "$STATE_FILE")"
  for binary in postgres initdb pg_ctl createdb psql; do
    version="$("$PG_BIN/$binary" --version)"
    [[ "$version" =~ PostgreSQL\)\ 19\. ]] || { echo "PostgreSQL 19 required: $version" >&2; exit 1; }
  done
  STATE_DIR="$(mktemp -d /tmp/ilmu360-verify.XXXXXX)"
  if ! (set -o noclobber; printf '%s\n' "$STATE_DIR" > "$STATE_FILE"); then
    rmdir "$STATE_DIR"
    echo "Verification instance already exists; run cleanup first." >&2
    exit 1
  fi
  touch "$STATE_DIR/owned"
  PID_FILE="$STATE_DIR/app.pid"
  trap 'cmd_cleanup >/dev/null || true' EXIT
  mkdir "$STATE_DIR/socket"
  "$PG_BIN/initdb" -D "$STATE_DIR/data" --username=postgres --auth=trust >/dev/null
  "$PG_BIN/pg_ctl" -D "$STATE_DIR/data" -l "$STATE_DIR/postgres.log" -o "-h '' -k $STATE_DIR/socket -p $DB_PORT" -w start >/dev/null
  "$PG_BIN/createdb" -h "$STATE_DIR/socket" -p "$DB_PORT" -U postgres "$DB_NAME"
  configure_environment
  php artisan migrate --seed --force >/dev/null
  php artisan serve --host=127.0.0.1 --port="${APP_URL##*:}" >"$STATE_DIR/serve.log" 2>&1 &
  echo $! > "$PID_FILE"
  for _ in $(seq 1 30); do
    if curl -fsS "$APP_URL/up" >/dev/null 2>&1 || curl -fsS "$APP_URL" >/dev/null 2>&1; then
      printf '{"status":"ready","url":"%s","pid":"%s","db":"%s"}\n' "$APP_URL" "$(cat "$PID_FILE")" "$DB_NAME"
      trap - EXIT
      return 0
    fi
    sleep 0.25
  done
  echo "App did not become ready. Inspect $STATE_DIR/serve.log" >&2
  exit 1
}

cmd_doctor() {
  load_state || { echo "No owned verification instance." >&2; return 1; }
  local rev pid_ok="false" http_code="000" db_ok="false"
  rev="$(git rev-parse --short HEAD 2>/dev/null || echo unknown)"
  if [[ -f "$PID_FILE" ]] && kill -0 "$(cat "$PID_FILE")" 2>/dev/null; then
    pid_ok="true"
  fi
  http_code="$(curl -sS -o /dev/null -w '%{http_code}' "$APP_URL/up" 2>/dev/null || echo 000)"
  if [[ "$("$PG_BIN/psql" -h "$STATE_DIR/socket" -p "$DB_PORT" -U postgres -d "$DB_NAME" -Atc "show server_version_num")" =~ ^19[0-9]{4}$ ]]; then
    db_ok=true
  fi
  printf '{"url":"%s","git_rev":"%s","managed_pid_alive":%s,"http_up_code":"%s","postgresql_19":%s}\n' \
    "$APP_URL" "$rev" "$pid_ok" "$http_code" "$db_ok"
  [[ "$pid_ok" == "true" && "$http_code" =~ ^[23] && "$db_ok" == "true" ]]
}

cmd_http() {
  local method="${1:-GET}" path="${2:-/}"
  local out code
  out="$(mktemp)"
  code="$(curl -sS -X "$method" -H 'Accept: application/json' -o "$out" -w '%{http_code}' "${APP_URL}${path}")"
  printf '{"method":"%s","path":"%s","status":%s,"body":%s}\n' \
    "$method" "$path" "$code" "$(python3 -c 'import json,sys; print(json.dumps(open(sys.argv[1]).read()[:2000]))' "$out")"
  rm -f "$out"
}

cmd_cache_check() {
  load_state || return 1
  configure_environment
  php artisan optimize:clear >/dev/null
  php artisan platform:cache
  php artisan route:cache
  php artisan config:cache
  php artisan optimize:clear >/dev/null
  echo '{"cache_check":"passed"}'
}

cmd_cleanup() {
  load_state || return 1
  if [[ -f "$PID_FILE" ]]; then
    local pid
    pid="$(cat "$PID_FILE")"
    if kill -0 "$pid" 2>/dev/null; then
      kill "$pid" 2>/dev/null || true
    fi
    rm -f "$PID_FILE"
  fi
  if [[ -f "$STATE_DIR/data/postmaster.pid" ]]; then
    "$PG_BIN/pg_ctl" -D "$STATE_DIR/data" -m fast -w stop >/dev/null || return 1
  fi
  rm -rf -- "$STATE_DIR"
  rm -f -- "$STATE_FILE"
  printf '{"cleaned":true,"artifacts_preserved":"%s"}\n' "$ARTIFACT_DIR"
}

case "${1:---help}" in
  launch) shift; cmd_launch "$@" ;;
  doctor) shift; cmd_doctor "$@" ;;
  http) shift; cmd_http "$@" ;;
  cache-check) shift; cmd_cache_check "$@" ;;
  cleanup) shift; cmd_cleanup "$@" ;;
  -h|--help|help) usage ;;
  *) echo "Unknown command: $1. Run 'verify-app --help'." >&2; exit 2 ;;
esac
