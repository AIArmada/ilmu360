#!/usr/bin/env bash
set -euo pipefail

root="$GITHUB_WORKSPACE"
baseline="$(dirname "$root")/ilmu360-baseline"
output="$RUNNER_TEMP/discovery"
test "$GITHUB_ACTIONS" = true
test "$APP_ENV" = testing
test "$DB_DATABASE" = ilmu360_discovery_benchmark
test "$PGHOST" = 127.0.0.1
test "$DB_HOST" = 127.0.0.1
test "$APP_URL" = http://127.0.0.1:8099
test -f "$output/fixture.json"
test -x "$root/frankenphp"
test -x "$baseline/frankenphp"
cmp "$root/frankenphp" "$baseline/frankenphp"
sed '/^{\$CADDY_SERVER_SERVER_NAME:/a\    bind 127.0.0.1' "$root/scripts/frankenphp/Caddyfile" > "$output/benchmark-Caddyfile"
grep -q "^    bind 127.0.0.1$" "$output/benchmark-Caddyfile"

server=""
cleanup() {
    if [[ -n "$server" ]]; then
        kill -- "-$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
        server=""
    fi
}
trap cleanup EXIT

run_revision() {
    local label="$1" checkout="$2" status=0
    local revision
    revision="$(git -C "$checkout" rev-parse HEAD)"
    docker exec "$REDIS_CONTAINER" redis-cli -n 1 FLUSHDB >/dev/null || return 1
    (cd "$checkout" && php artisan cache:clear database --no-interaction) || return 1
    (
        cd "$checkout"
        exec setsid php artisan octane:frankenphp --host=127.0.0.1 --port=8099 --admin-port=8100 --workers=4 --max-requests=500 --caddyfile="$output/benchmark-Caddyfile" --no-interaction
    ) > "$output/$label-server.log" 2>&1 &
    server=$!
    for _ in $(seq 1 60); do
        if curl --max-time 2 -fsS "$APP_URL/up" >/dev/null; then
            break
        fi
        kill -0 "$server" || return 1
        sleep 1
    done
    curl --max-time 5 -fsS "$APP_URL/up" >/dev/null || return 1
    timeout --kill-after=10s 28m python3 "$root/scripts/benchmark-public-discovery.py" --base-url "$APP_URL" --tier "$TIER" --fixture-report "$output/fixture.json" --revision "$revision" --writer-checkout "$checkout" --workers 4 --requests-per-case 100 --timeout 30 --duration-limit 1500 --output "$output/$label-http.json" --confirm-disposable-environment || status=$?
    printf '%s HTTP exit status: %s\n' "$label" "$status"
    psql -X -d "$DB_DATABASE" -c "SELECT datname, numbackends, xact_commit, xact_rollback, blks_read, blks_hit, temp_files, temp_bytes, deadlocks FROM pg_stat_database WHERE datname = current_database()" > "$output/$label-db-stats.txt" || status=1
    cleanup
    mkdir -p "$output/$label-plans"
    for scenario in majlis-browse institusi-browse penceramah-browse rujukan-browse tempat-browse majlis-search institusi-search penceramah-search rujukan-search tempat-search majlis-typo majlis-page-2; do
        docker exec "$REDIS_CONTAINER" redis-cli -n 1 FLUSHDB >/dev/null || return 1
        (cd "$checkout" && php artisan cache:clear database --no-interaction) || return 1
        local report="$output/$label-plans/$scenario.json"
        timeout 180 php "$root/scripts/capture-discovery-plans.php" "$checkout" "$scenario" "$report" > "$output/$label-plans/$scenario.log" 2>&1 || status=1
        if ! test -s "$report"; then
            printf '%s: missing execution-plan report for %s\n' "$label" "$scenario" >&2
            status=1
        fi
    done
    return "$status"
}

baseline_status=0
candidate_status=0
run_revision baseline "$baseline" || baseline_status=$?
cleanup
run_revision candidate "$root" || candidate_status=$?
cleanup
printf '{"baseline_exit":%d,"candidate_exit":%d}\n' "$baseline_status" "$candidate_status" > "$output/result.json"
test "$baseline_status" -eq 0 && test "$candidate_status" -eq 0
