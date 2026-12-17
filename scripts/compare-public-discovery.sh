#!/usr/bin/env bash
# Collection orchestrator for the disposable discovery benchmark environment.
# It records per-stage outcomes in result.json; the summary/final gate decides
# whether collected evidence meets the hosted functional release contract.
set -uo pipefail

root="${GITHUB_WORKSPACE:?GITHUB_WORKSPACE is required}"
baseline="$(dirname "$root")/ilmu360-baseline"
output="$RUNNER_TEMP/discovery"
mkdir -p "$output"
test "$GITHUB_ACTIONS" = true || { printf 'Discovery benchmark requires GitHub Actions environment.\n' >&2; exit 1; }
test "$APP_ENV" = testing || { printf 'Discovery benchmark requires testing environment.\n' >&2; exit 1; }
test "$DB_DATABASE" = ilmu360_discovery_benchmark || { printf 'Discovery benchmark requires disposable database.\n' >&2; exit 1; }
test "$PGHOST" = 127.0.0.1 || { printf 'Discovery benchmark requires loopback PostgreSQL.\n' >&2; exit 1; }
test "$DB_HOST" = 127.0.0.1 || { printf 'Discovery benchmark requires loopback PostgreSQL.\n' >&2; exit 1; }
test "$APP_URL" = http://127.0.0.1:8099 || { printf 'Discovery benchmark requires loopback application URL.\n' >&2; exit 1; }
test -f "$output/fixture.json" || { printf 'Discovery benchmark requires an exact fixture report.\n' >&2; exit 1; }
test -x "$root/frankenphp" || { printf 'Discovery benchmark requires installed FrankenPHP.\n' >&2; exit 1; }
test -n "${REDIS_CONTAINER:-}" || { printf 'Discovery benchmark requires disposable Redis container.\n' >&2; exit 1; }
redis_container="$REDIS_CONTAINER"
postgres_container="${POSTGRES_CONTAINER:-}"
profile_only="${DISCOVERY_PROFILE_ONLY:-false}"
diagnostics="${DISCOVERY_DIAGNOSTICS:-false}"
if [[ "$profile_only" != true ]]; then
    test -x "$baseline/frankenphp" || { printf 'Discovery comparison requires the exact baseline checkout.\n' >&2; exit 1; }
    cmp "$root/frankenphp" "$baseline/frankenphp" || { printf 'Baseline and candidate FrankenPHP binaries differ.\n' >&2; exit 1; }
fi

python3 "$root/scripts/benchmark-public-discovery.py" --list-cases > "$output/scenarios.tsv" || exit 1
schedule_cases="$(awk -F '\t' '$1 ~ /^majlis-/ {n++} END {print n+0}' "$output/scenarios.tsv")"
test "$schedule_cases" -gt 0 || { printf 'No schedule scenarios found.\n' >&2; exit 1; }
expected_schedule_total=$(( schedule_cases * 101 ))
sed -e '/^{\$CADDY_SERVER_SERVER_NAME:/a\    bind 127.0.0.1' \
    -e 's/^    php_server$/    php_server {\n        index frankenphp-worker.php\n        try_files {path} frankenphp-worker.php\n        resolve_root_symlink\n    }/' \
    -e 's|^        output file .*|        output stderr\n        format json|' \
    "$root/scripts/frankenphp/Caddyfile" > "$output/benchmark.Caddyfile"
grep -q "^    bind 127.0.0.1$" "$output/benchmark.Caddyfile" || { printf 'Benchmark Caddyfile did not bind loopback.\n' >&2; exit 1; }
grep -q "^        index frankenphp-worker.php$" "$output/benchmark.Caddyfile" || { printf 'Benchmark Caddyfile did not route through Octane worker.\n' >&2; exit 1; }

server_pid=""
sampler_pid=""
export PGOPTIONS="${PGOPTIONS:-} -c statement_timeout=25000 -c lock_timeout=10000 -c log_temp_files=0 -c log_min_error_statement=error"

stop_sampler() {
    if [[ -n "$sampler_pid" ]]; then
        kill "$sampler_pid" 2>/dev/null || true
        wait "$sampler_pid" 2>/dev/null || true
        sampler_pid=""
    fi
}

stop_server() {
    if [[ -n "$server_pid" ]]; then
        kill -- "-$server_pid" 2>/dev/null || true
        for _ in $(seq 1 10); do
            if ! kill -0 -- "-$server_pid" 2>/dev/null; then
                break
            fi
            sleep 1
        done
        kill -KILL -- "-$server_pid" 2>/dev/null || true
        wait "$server_pid" 2>/dev/null || true
        server_pid=""
    fi
}

stop_services() {
    stop_sampler
    stop_server
}

cleanup() {
    stop_services
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

verify_fixture_author() {
    test "$(psql -X -At --set=ON_ERROR_STOP=1 -d "$DB_DATABASE" -c "select count(*) from persons where slug = 'benchmark-person-1' and status = 'verified'")" = 1
}

reset_trial_state() {
    local checkout="$1" status=0
    psql -X --set=ON_ERROR_STOP=1 -d "$DB_DATABASE" \
        -c "UPDATE persons SET status = 'verified', updated_at = now() WHERE slug = 'benchmark-person-1' AND status <> 'verified'" >/dev/null 2>&1 || status=1
    verify_fixture_author >/dev/null 2>&1 || status=1
    psql -X --set=ON_ERROR_STOP=1 -d "$DB_DATABASE" \
        -c 'ANALYZE events; ANALYZE event_occurrences; ANALYZE event_sessions; ANALYZE institutions; ANALYZE persons; ANALYZE venues; ANALYZE "references"; ANALYZE addresses;' >/dev/null 2>&1 || status=1
    docker exec "$redis_container" redis-cli -n 1 FLUSHDB >/dev/null 2>&1 || status=1
    (cd "$checkout" && php artisan cache:clear database --no-interaction >/dev/null 2>&1) || status=1
    return "$status"
}

sample_connections() {
    local destination="$1"
    : > "$destination" || return 1
    printf 'observed_at,connections,active,lock_waits\n' >> "$destination" || return 1
    while true; do
        if ! timeout --kill-after=2s 5s psql -X -At -F , --set=ON_ERROR_STOP=1 -d "$DB_DATABASE" \
            -c "SELECT clock_timestamp(), count(*), count(*) FILTER (WHERE state = 'active'), count(*) FILTER (WHERE wait_event_type = 'Lock') FROM pg_stat_activity WHERE datname = current_database() AND pid <> pg_backend_pid()" >> "$destination"; then
            : > "$destination.failed"
            return 1
        fi
        sleep 1
    done
}

start_sampler() {
    local label="$1"
    rm -f "$output/$label-connections.csv" "$output/$label-connections.csv.failed"
    sample_connections "$output/$label-connections.csv" &
    sampler_pid=$!
}

start_server() {
    local label="$1" checkout="$2"
    : > "$output/$label-server.log"
    if [[ ! -f "$checkout/public/frankenphp-worker.php" ]]; then
        cp "$checkout/vendor/laravel/octane/src/Commands/stubs/frankenphp-worker.php" "$checkout/public/frankenphp-worker.php" || return 1
    fi
    (
        cd "$checkout" || exit 1
        export APP_BASE_PATH="$checkout" APP_PUBLIC_PATH="$checkout/public"
        export LARAVEL_OCTANE=1 MAX_REQUESTS=500 REQUEST_MAX_EXECUTION_TIME=30
        export CADDY_SERVER_ADMIN_HOST=127.0.0.1 CADDY_SERVER_ADMIN_PORT=8100
        export CADDY_SERVER_SERVER_NAME=http://127.0.0.1:8099 CADDY_SERVER_WORKER_DIRECTIVE='num 4'
        exec setsid ./frankenphp run --config "$output/benchmark.Caddyfile" --adapter caddyfile
    ) > "$output/$label-server.log" 2>&1 &
    server_pid=$!
    printf '%s: waiting for FrankenPHP readiness (pid %s)\n' "$label" "$server_pid"
    for _ in $(seq 1 60); do
        if curl --max-time 2 -fs "$APP_URL/up" >/dev/null 2>&1; then
            break
        fi
        if ! kill -0 "$server_pid" 2>/dev/null; then
            break
        fi
        sleep 1
    done
    if ! curl --max-time 5 -fsS "$APP_URL/up" >/dev/null 2>&1; then
        printf '%s: FrankenPHP failed readiness\n' "$label" >&2
        return 1
    fi
    printf '%s: FrankenPHP ready; starting workload\n' "$label"
    return 0
}

capture_postgres_log() {
    local destination="$1" since="$2"
    : > "$destination" || return 1
    test -n "$postgres_container" || return 1
    docker logs --since "$since" "$postgres_container" > "$destination" 2>&1
}

read_deadlock_count() {
    local count
    count="$(psql -X -At --set=ON_ERROR_STOP=1 -d "$DB_DATABASE" -c 'SELECT deadlocks FROM pg_stat_database WHERE datname = current_database()')" || return 1
    [[ "$count" =~ ^[0-9]+$ ]] || return 1
    printf '%s\n' "$count"
}

read_temp_counts() {
    local counts
    counts="$(psql -X -At -F , --set=ON_ERROR_STOP=1 -d "$DB_DATABASE" -c 'SELECT temp_files, temp_bytes FROM pg_stat_database WHERE datname = current_database()')" || return 1
    [[ "$counts" =~ ^[0-9]+,[0-9]+$ ]] || return 1
    printf '%s\n' "$counts"
}

run_trial() {
    local label="$1" checkout="$2" revision="$3"
    trial_workload_exit=0
    trial_checks_exit=0
    trial_content_exit=0
    stop_services
    if ! reset_trial_state "$checkout"; then
        printf '%s: state reset failed\n' "$label" >&2
        trial_checks_exit=1
    fi
    local deadlocks_before="" deadlocks_after=""
    if ! deadlocks_before="$(read_deadlock_count)"; then
        printf '%s: failed to read initial PostgreSQL deadlock count\n' "$label" >&2
        trial_checks_exit=1
    fi
    local temp_before="" temp_after=""
    if ! temp_before="$(read_temp_counts)"; then
        printf '%s: failed to read initial PostgreSQL temp counters\n' "$label" >&2
        trial_checks_exit=1
    fi
    if ! start_server "$label" "$checkout"; then
        tail -n 40 "$output/$label-server.log" >&2 || true
        trial_checks_exit=1
        trial_workload_exit=125
        trial_content_exit=125
        stop_services
        return 1
    fi
    start_sampler "$label"
    local trial_started
    trial_started="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    local -a diagnostic_args=()
    if [[ "$label" == baseline && "${DISCOVERY_FULL_COMPARATOR_DIAGNOSTICS:-false}" == true ]]; then
        diagnostic_args+=(--diagnose-first-pass-errors)
    elif [[ "$label" == baseline ]]; then
        diagnostic_args+=(--comparator-server-log "$output/$label-server.log")
    fi
    timeout --kill-after=10s 28m python3 "$root/scripts/benchmark-public-discovery.py" \
        --base-url "$APP_URL" --tier "$TIER" --fixture-report "$output/fixture.json" \
        --revision "$revision" --writer-checkout "$checkout" --workers 4 \
        --requests-per-case 100 --timeout 30 --duration-limit 1500 \
        --output "$output/$label-http.json" --confirm-disposable-environment "${diagnostic_args[@]}" || trial_workload_exit=$?
    local sampler_alive=0
    if kill -0 "$sampler_pid" 2>/dev/null; then
        sampler_alive=1
    fi
    if [[ -e "$output/$label-connections.csv.failed" || "$sampler_alive" -ne 1 ]]; then
        printf '%s connection sampler failed\n' "$label" >&2
        trial_checks_exit=1
    fi
    stop_sampler
    if ! capture_postgres_log "$output/$label-postgres.log" "$trial_started"; then
        printf '%s: PostgreSQL log capture failed\n' "$label" >&2
        trial_checks_exit=1
    fi
    if ! verify_fixture_author; then
        printf '%s: fixture author was not restored after the workload\n' "$label" >&2
        trial_checks_exit=1
    fi
    printf '%s HTTP exit status: %s\n' "$label" "$trial_workload_exit"
    if ! psql -X -d "$DB_DATABASE" -c "SELECT datname, numbackends, xact_commit, xact_rollback, blks_read, blks_hit, temp_files, temp_bytes, deadlocks FROM pg_stat_database WHERE datname = current_database()" > "$output/$label-db-stats.txt" 2>&1; then
        trial_checks_exit=1
    fi
    python3 "$root/scripts/verify-discovery-benchmark.py" rendered-http \
        "$output/$label-http.json" "$output/$label-schedule-content.json" "$expected_schedule_total" >/dev/null 2>&1 || trial_content_exit=1
    if [[ "$label" == candidate ]]; then
        local telemetry_exit=0
        python3 "$root/scripts/verify-discovery-benchmark.py" http \
            "$output/candidate-server.log" "$output/candidate-schedule-telemetry.json" "$expected_schedule_total" >/dev/null 2>&1 || telemetry_exit=$?
        if [[ "$telemetry_exit" -ne 0 ]]; then
            trial_checks_exit=1
        fi
        if [[ "$trial_content_exit" -ne 0 ]]; then
            trial_checks_exit=1
        fi
    fi
    stop_services
    if ! deadlocks_after="$(read_deadlock_count)"; then
        printf '%s: failed to read final PostgreSQL deadlock count\n' "$label" >&2
        trial_checks_exit=1
    fi
    if [[ -z "$deadlocks_before" || -z "$deadlocks_after" || "$deadlocks_before" != "$deadlocks_after" ]]; then
        printf '%s: PostgreSQL deadlock count changed or could not be verified (%s -> %s)\n' "$label" "$deadlocks_before" "$deadlocks_after" >&2
        trial_checks_exit=1
    fi
    printf '{"before":%s,"after":%s}\n' "${deadlocks_before:-null}" "${deadlocks_after:-null}" > "$output/$label-deadlocks.json" || trial_checks_exit=1
    if ! temp_after="$(read_temp_counts)"; then
        printf '%s: failed to read final PostgreSQL temp counters\n' "$label" >&2
        trial_checks_exit=1
    fi
    local temp_before_files="" temp_before_bytes="" temp_after_files="" temp_after_bytes=""
    if [[ "$temp_before" =~ ^([0-9]+),([0-9]+)$ ]]; then
        temp_before_files="${BASH_REMATCH[1]}"
        temp_before_bytes="${BASH_REMATCH[2]}"
    fi
    if [[ "$temp_after" =~ ^([0-9]+),([0-9]+)$ ]]; then
        temp_after_files="${BASH_REMATCH[1]}"
        temp_after_bytes="${BASH_REMATCH[2]}"
    fi
    local temp_delta_files="null" temp_delta_bytes="null"
    if [[ -n "$temp_before_files" && -n "$temp_after_files" ]]; then
        temp_delta_files=$(( temp_after_files - temp_before_files ))
        temp_delta_bytes=$(( temp_after_bytes - temp_before_bytes ))
    fi
    printf '{"before_files":%s,"before_bytes":%s,"after_files":%s,"after_bytes":%s,"delta_files":%s,"delta_bytes":%s}\n' "${temp_before_files:-null}" "${temp_before_bytes:-null}" "${temp_after_files:-null}" "${temp_after_bytes:-null}" "$temp_delta_files" "$temp_delta_bytes" > "$output/$label-temp.json" || trial_checks_exit=1
    if [[ "$trial_workload_exit" -ne 0 || "$trial_checks_exit" -ne 0 ]]; then
        return 1
    fi
    if [[ "$label" == baseline && "$trial_content_exit" -ne 0 ]]; then
        return 1
    fi
    return 0
}

capture_plans() {
    local label="$1" checkout="$2"
    local scenarios="$output/scenarios.tsv"
    local status=0
    mkdir -p "$output/$label-plans"
    while IFS=$'\t' read -r scenario path; do
        [[ -n "$scenario" ]] || continue
        printf '%s: capture SQL plan %s\n' "$label" "$scenario"
        docker exec "$redis_container" redis-cli -n 1 FLUSHDB >/dev/null || status=1
        (cd "$checkout" && php artisan cache:clear database --no-interaction >/dev/null) || status=1
        local report="$output/$label-plans/$scenario.json"
        rm -f "$report"
        local require_fuzzy=false
        if [[ "$label" == candidate ]]; then require_fuzzy=true; fi
        DISCOVERY_REQUIRE_FUZZY_PLAN="$require_fuzzy" timeout 180 php "$root/scripts/capture-discovery-plans.php" \
            "$checkout" "$scenario" "$path" "$report" > "$output/$label-plans/$scenario.log" 2>&1 || status=1
        if [[ ! -s "$report" ]]; then
            printf '%s: missing execution-plan report for %s\n' "$label" "$scenario" >&2
            status=1
        fi
    done < "$scenarios"
    return "$status"
}

run_profile_candidate() {
    local revision="$1" status=0
    stop_services
    if ! reset_trial_state "$root"; then
        status=1
    fi
    if ! start_server candidate "$root"; then
        tail -n 40 "$output/candidate-server.log" >&2 || true
        stop_services
        return 1
    fi
    start_sampler candidate
    timeout --kill-after=10s 28m python3 "$root/scripts/benchmark-discovery-cache-profile.py" \
        --checkout "$root" --redis-container "$redis_container" --tier "$TIER" \
        --fixture-report "$output/fixture.json" --revision "$revision" \
        --output "$output/candidate-cache-profile.json" --confirm-disposable-environment || status=$?
    local sampler_alive=0
    if kill -0 "$sampler_pid" 2>/dev/null; then sampler_alive=1; fi
    if [[ -e "$output/candidate-connections.csv.failed" || "$sampler_alive" -ne 1 ]]; then
        status=1
    fi
    stop_sampler
    python3 "$root/scripts/verify-discovery-benchmark.py" http \
        "$output/candidate-server.log" "$output/candidate-schedule-content.json" "$(( schedule_cases * 40 ))" >/dev/null 2>&1 || status=1
    python3 "$root/scripts/verify-discovery-benchmark.py" finalize-profile \
        "$output/candidate-cache-profile.json" "$output/candidate-cache-profile.json" "$output/candidate-schedule-content.json" >/dev/null 2>&1 || status=1
    if [[ "${DISCOVERY_MOBILE_UX:-false}" == true ]]; then
        timeout --kill-after=10s 10m node "$root/scripts/measure-public-discovery-ux.mjs" \
            "$APP_URL" "$output/candidate-mobile-ux.json" || status=1
    fi
    stop_services
    return "$status"
}

if [[ "$profile_only" == true ]]; then
    candidate_revision="$(git -C "$root" rev-parse HEAD)" || exit 1
    [[ "$candidate_revision" =~ ^[0-9a-f]{40}$ ]] || { printf 'Invalid candidate revision.\n' >&2; exit 1; }
    run_profile_candidate "$candidate_revision"
    exit $?
fi

baseline_revision="$(git -C "$baseline" rev-parse HEAD)" || exit 1
candidate_revision="$(git -C "$root" rev-parse HEAD)" || exit 1
[[ "$baseline_revision" =~ ^[0-9a-f]{40}$ ]] || { printf 'Invalid baseline revision.\n' >&2; exit 1; }
[[ "$candidate_revision" =~ ^[0-9a-f]{40}$ ]] || { printf 'Invalid candidate revision.\n' >&2; exit 1; }

baseline_status=0
run_trial baseline "$baseline" "$baseline_revision" || baseline_status=$?
baseline_workload_exit="$trial_workload_exit"
baseline_checks_exit="$trial_checks_exit"
baseline_content_exit="$trial_content_exit"
baseline_exit=0
if [[ "$baseline_workload_exit" -ne 0 || "$baseline_checks_exit" -ne 0 || "$baseline_content_exit" -ne 0 ]]; then
    baseline_exit=1
fi

candidate_status=0
run_trial candidate "$root" "$candidate_revision" || candidate_status=$?
candidate_workload_exit="$trial_workload_exit"
candidate_checks_exit="$trial_checks_exit"
candidate_exit=0
if [[ "$candidate_workload_exit" -ne 0 || "$candidate_checks_exit" -ne 0 ]]; then
    candidate_exit=1
fi

rm -f "$output/baseline-schedule-parity.json" "$output/candidate-schedule-parity.json" "$output/schedule-parity.json"
semantic_state_exit=0
reset_trial_state "$root" >/dev/null 2>&1 || semantic_state_exit=1
baseline_semantic_capture_exit=0
DISCOVERY_VERIFY_NEARBY_ORACLE=false timeout --kill-after=10s 12m php "$root/scripts/capture-discovery-schedule-parity.php" \
    "$baseline" "$baseline_revision" "$output/fixture.json" "$output/scenarios.tsv" \
    "$output/baseline-schedule-parity.json" > "$output/baseline-schedule-parity.log" 2>&1 || baseline_semantic_capture_exit=$?
candidate_semantic_capture_exit=0
DISCOVERY_VERIFY_NEARBY_ORACLE=true timeout --kill-after=10s 12m php "$root/scripts/capture-discovery-schedule-parity.php" \
    "$root" "$candidate_revision" "$output/fixture.json" "$output/scenarios.tsv" \
    "$output/candidate-schedule-parity.json" > "$output/candidate-schedule-parity.log" 2>&1 || candidate_semantic_capture_exit=$?
parity_exit=0
python3 "$root/scripts/verify-discovery-benchmark.py" parity \
    "$output/baseline-schedule-parity.json" "$output/schedule-parity.json" \
    "$output/candidate-schedule-parity.json" "$baseline_revision" "$candidate_revision" \
    > "$output/schedule-parity.log" 2>&1 || parity_exit=$?
if [[ "$semantic_state_exit" -ne 0 ]]; then
    parity_exit=1
fi

diagnostics_exit=0
if [[ "$diagnostics" == true ]]; then
    capture_plans baseline "$baseline" || diagnostics_exit=1
    capture_plans candidate "$root" || diagnostics_exit=1
fi

printf '{"baseline_exit":%d,"baseline_workload_exit":%d,"baseline_checks_exit":%d,"baseline_content_exit":%d,"baseline_semantic_capture_exit":%d,"candidate_exit":%d,"candidate_workload_exit":%d,"candidate_checks_exit":%d,"candidate_semantic_capture_exit":%d,"parity_exit":%d,"diagnostics_exit":%d}\n' \
    "$baseline_exit" "$baseline_workload_exit" "$baseline_checks_exit" "$baseline_content_exit" "$baseline_semantic_capture_exit" \
    "$candidate_exit" "$candidate_workload_exit" "$candidate_checks_exit" "$candidate_semantic_capture_exit" "$parity_exit" \
    "$diagnostics_exit" \
    > "$output/result.json" || exit 1

printf 'Discovery collection finished: baseline=%s candidate=%s parity=%s diagnostics=%s\n' "$baseline_exit" "$candidate_exit" "$parity_exit" "$diagnostics_exit"
exit 0
