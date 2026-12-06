#!/usr/bin/env bash
set -euo pipefail

container="${POSTGRES_CONTAINER:?PostgreSQL service container is required}"
query() {
    docker exec "$container" psql -v ON_ERROR_STOP=1 -U postgres -d ilmu360_test -Atqc "$1"
}

version=$(query 'SHOW server_version_num')
data_dir=$(query 'SHOW data_directory')
storage=$(docker exec "$container" stat -f -c %T "$data_dir")

if [[ ! "$version" =~ ^19[0-9]{4}$ || "$storage" != tmpfs ]]; then
    echo "Expected PostgreSQL 19 on tmpfs; got version=$version storage=$storage" >&2
    exit 1
fi

printf 'PostgreSQL version=%s data_directory=%s storage=%s\n' "$version" "$data_dir" "$storage"
docker exec "$container" df -h "$data_dir"
printf 'PostgreSQL max_locks_per_transaction=%s max_connections=%s\n' "$(query 'SHOW max_locks_per_transaction')" "$(query 'SHOW max_connections')"

for setting in "fsync = off" "synchronous_commit = off" "full_page_writes = off" "checkpoint_timeout = '1h'"; do
    query "ALTER SYSTEM SET $setting"
done
query 'SELECT pg_reload_conf()' | grep -qx t

for attempt in {1..20}; do
    actual=$(query "SELECT string_agg(name || '=' || setting, ',' ORDER BY name) FROM pg_settings WHERE name IN ('fsync','synchronous_commit','full_page_writes','checkpoint_timeout')")
    if [[ "$actual" == "checkpoint_timeout=3600,fsync=off,full_page_writes=off,synchronous_commit=off" ]]; then
        echo "Ephemeral PostgreSQL settings: $actual"
        exit 0
    fi
    sleep 0.25
done
echo "PostgreSQL did not apply CI settings: $actual" >&2
exit 1
