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
python3 "$root/scripts/benchmark-public-discovery.py" --list-cases > "$output/scenarios.tsv"
schedule_cases="$(awk -F '\t' '$1 ~ /^majlis-/ {n++} END {print n+0}' "$output/scenarios.tsv")"
test "$schedule_cases" -gt 0
sed -e '/^{\$CADDY_SERVER_SERVER_NAME:/a\    bind 127.0.0.1' \
    -e 's/^    php_server$/    php_server {\n        index frankenphp-worker.php\n        try_files {path} frankenphp-worker.php\n        resolve_root_symlink\n    }/' \
    "$root/scripts/frankenphp/Caddyfile" > "$output/benchmark.Caddyfile"
grep -q "^    bind 127.0.0.1$" "$output/benchmark.Caddyfile"
grep -q "^        index frankenphp-worker.php$" "$output/benchmark.Caddyfile"

server=""
sampler=""
cleanup() {
    if [[ -n "$sampler" ]]; then
        kill "$sampler" 2>/dev/null || true
        wait "$sampler" 2>/dev/null || true
        sampler=""
    fi
    if [[ -n "$server" ]]; then
        kill -- "-$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
        server=""
    fi
}
trap cleanup EXIT

verify_fixture_author() {
    test "$(psql -X -At --set=ON_ERROR_STOP=1 -d "$DB_DATABASE" -c "select count(*) from persons where slug = 'benchmark-person-1' and status = 'verified'")" = 1
}

sample_connections() {
    local destination="$1"
    printf 'observed_at,connections,active,lock_waits\n' > "$destination"
    while true; do
        psql -X -At -F , --set=ON_ERROR_STOP=1 -d "$DB_DATABASE" -c "SELECT clock_timestamp(), count(*), count(*) FILTER (WHERE state = 'active'), count(*) FILTER (WHERE wait_event_type = 'Lock') FROM pg_stat_activity WHERE datname = current_database() AND pid <> pg_backend_pid()" >> "$destination" || return 1
        sleep 1
    done
}

initialize_candidate_projection() {
    local checkout="$1" started status=0
    started="$(date +%s)"
    (cd "$checkout" && timeout 60m php artisan discovery:backfill-projections --no-interaction) > "$output/candidate-projection-initialization.log" 2>&1 || status=$?
    printf '{"exit":%d,"duration_seconds":%d}\n' "$status" "$(( $(date +%s) - started ))" > "$output/candidate-projection-initialization.json"
    if [[ "$status" -ne 0 ]]; then
        tail -n 40 "$output/candidate-projection-initialization.log" >&2
        return 1
    fi
    psql -X -At --set=ON_ERROR_STOP=1 -d "$DB_DATABASE" -f "$root/scripts/verify-discovery-projection-fixture.sql" > "$output/candidate-projection-counts.json" || return 1
    python3 "$root/scripts/verify-discovery-projection-benchmark.py" fixture "$output/candidate-projection-counts.json" "$output/candidate-projection-fixture.json" || return 1
    psql -X --set=ON_ERROR_STOP=1 -d "$DB_DATABASE" -c 'ANALYZE event_discovery_projections; ANALYZE event_occurrence_discovery;' || return 1
}

run_revision() {
    local label="$1" checkout="$2" status=0
    local revision
    revision="$(git -C "$checkout" rev-parse HEAD)"
    verify_fixture_author || return 1
    if [[ "$label" == candidate ]]; then
        initialize_candidate_projection "$checkout" || return 1
    fi
    docker exec "$REDIS_CONTAINER" redis-cli -n 1 FLUSHDB >/dev/null || return 1
    (cd "$checkout" && php artisan cache:clear database --no-interaction) || return 1
    (
        cd "$checkout"
        if [[ ! -f public/frankenphp-worker.php ]]; then
            cp vendor/laravel/octane/src/Commands/stubs/frankenphp-worker.php public/frankenphp-worker.php
        fi
        export APP_BASE_PATH="$checkout" APP_PUBLIC_PATH="$checkout/public"
        export LARAVEL_OCTANE=1 MAX_REQUESTS=500 REQUEST_MAX_EXECUTION_TIME=30
        export CADDY_SERVER_ADMIN_HOST=127.0.0.1 CADDY_SERVER_ADMIN_PORT=8100
        export CADDY_SERVER_SERVER_NAME=http://127.0.0.1:8099 CADDY_SERVER_WORKER_DIRECTIVE='num 4'
        exec setsid ./frankenphp run --config "$output/benchmark.Caddyfile" --adapter caddyfile
    ) > "$output/$label-server.log" 2>&1 &
    server=$!
    for _ in $(seq 1 60); do
        if curl --max-time 2 -fsS "$APP_URL/up" >/dev/null; then
            break
        fi
        if ! kill -0 "$server" 2>/dev/null; then
            break
        fi
        sleep 1
    done
    if ! curl --max-time 5 -fsS "$APP_URL/up" >/dev/null; then
        tail -n 40 "$output/$label-server.log" >&2
        cleanup
        return 1
    fi
    sample_connections "$output/$label-connections.csv" &
    sampler=$!
    if [[ "${DISCOVERY_PROFILE_ONLY:-false}" == true ]]; then
        timeout --kill-after=10s 28m python3 "$root/scripts/benchmark-discovery-cache-profile.py" --checkout "$checkout" --redis-container "$REDIS_CONTAINER" --tier "$TIER" --fixture-report "$output/fixture.json" --revision "$revision" --output "$output/$label-cache-profile.json" --confirm-disposable-environment || status=$?
        if ! kill -0 "$sampler" 2>/dev/null; then
            status=1
        fi
        python3 "$root/scripts/verify-discovery-projection-benchmark.py" http "$output/$label-server.log" "$output/$label-schedule-content.json" "$(( schedule_cases * 40 ))" || status=1
        python3 "$root/scripts/verify-discovery-projection-benchmark.py" finalize-profile "$output/$label-cache-profile.json" "$output/$label-cache-profile.json" "$output/candidate-projection-fixture.json" "$output/$label-schedule-content.json" || status=1
        if [[ "$TIER" == baseline || "$TIER" == growth ]]; then
            timeout --kill-after=10s 10m node "$root/scripts/measure-public-discovery-ux.mjs" "$APP_URL" "$output/$label-mobile-ux.json" || status=1
        fi
        cleanup
        return "$status"
    fi
    timeout --kill-after=10s 28m python3 "$root/scripts/benchmark-public-discovery.py" --base-url "$APP_URL" --tier "$TIER" --fixture-report "$output/fixture.json" --revision "$revision" --writer-checkout "$checkout" --workers 4 --requests-per-case 100 --timeout 30 --duration-limit 1500 --output "$output/$label-http.json" --confirm-disposable-environment || status=$?
    if ! kill -0 "$sampler" 2>/dev/null; then
        printf '%s connection sampler failed\n' "$label" >&2
        status=1
    fi
    verify_fixture_author || status=1
    printf '%s HTTP exit status: %s\n' "$label" "$status"
    psql -X -d "$DB_DATABASE" -c "SELECT datname, numbackends, xact_commit, xact_rollback, blks_read, blks_hit, temp_files, temp_bytes, deadlocks FROM pg_stat_database WHERE datname = current_database()" > "$output/$label-db-stats.txt" || status=1
    cleanup
    if [[ "$label" == candidate || "${DISCOVERY_COMPARATOR:-normalized}" == normalized ]]; then
        python3 "$root/scripts/verify-discovery-projection-benchmark.py" http "$output/$label-server.log" "$output/$label-schedule-content.json" "$(( schedule_cases * 101 ))" || status=1
    fi
    mkdir -p "$output/$label-plans"
    while IFS=
        docker exec "$REDIS_CONTAINER" redis-cli -n 1 FLUSHDB >/dev/null || return 1
        (cd "$checkout" && php artisan cache:clear database --no-interaction) || return 1
        local report="$output/$label-plans/$scenario.json"
        timeout 180 php "$root/scripts/capture-discovery-plans.php" "$checkout" "$scenario" "$path" "$report" > "$output/$label-plans/$scenario.log" 2>&1 || status=1
        if ! test -s "$report"; then
            printf '%s: missing execution-plan report for %s\n' "$label" "$scenario" >&2
            status=1
        fi
    done < "$output/scenarios.tsv"
    return "$status"
}

if [[ "${DISCOVERY_PROFILE_ONLY:-false}" == true ]]; then
    run_revision candidate "$root"
    exit $?
fi

baseline_status=0
candidate_status=0
run_revision baseline "$baseline" || baseline_status=$?
cleanup
run_revision candidate "$root" || candidate_status=$?
cleanup
printf '{"baseline_exit":%d,"candidate_exit":%d}\n' "$baseline_status" "$candidate_status" > "$output/result.json"
test "$baseline_status" -eq 0 && test "$candidate_status" -eq 0
\t' read -r scenario path; do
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

if [[ "${DISCOVERY_PROFILE_ONLY:-false}" == true ]]; then
    run_revision candidate "$root"
    exit $?
fi

baseline_status=0
candidate_status=0
run_revision baseline "$baseline" || baseline_status=$?
cleanup
run_revision candidate "$root" || candidate_status=$?
cleanup
printf '{"baseline_exit":%d,"candidate_exit":%d}\n' "$baseline_status" "$candidate_status" > "$output/result.json"
test "$baseline_status" -eq 0 && test "$candidate_status" -eq 0
