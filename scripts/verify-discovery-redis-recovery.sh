#!/usr/bin/env bash
set -euo pipefail

test "$GITHUB_ACTIONS" = true
test "$APP_ENV" = testing
test "$DB_DATABASE" = ilmu360_discovery_benchmark
test "$DB_HOST" = 127.0.0.1
test -n "$REDIS_CONTAINER"

output="$RUNNER_TEMP/discovery"
mkdir -p "$output"
state="$output/redis-generation.txt"
probe() {
    php scripts/verify-discovery-redis-recovery.php "$1" "$state" | tee -a "$output/redis-recovery.log"
}

trap 'docker start "$REDIS_CONTAINER" >/dev/null 2>&1 || true' EXIT
probe prime
docker exec "$REDIS_CONTAINER" redis-cli SAVE >/dev/null
docker stop "$REDIS_CONTAINER" >/dev/null
probe invalidate
docker start "$REDIS_CONTAINER" >/dev/null
for _ in $(seq 1 30); do
    if docker exec "$REDIS_CONTAINER" redis-cli ping | grep -qx PONG; then
        break
    fi
    sleep 1
done
docker exec "$REDIS_CONTAINER" redis-cli ping | grep -qx PONG
probe recover
trap - EXIT
