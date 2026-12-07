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

docker exec -i "$container" psql -v ON_ERROR_STOP=1 -U postgres -d ilmu360_test -Atq <<'SQL'
ALTER SYSTEM SET fsync = off;
ALTER SYSTEM SET synchronous_commit = off;
ALTER SYSTEM SET full_page_writes = off;
ALTER SYSTEM SET checkpoint_timeout = '1h';
ALTER SYSTEM SET autovacuum = off;
ALTER SYSTEM SET jit = off;
ALTER SYSTEM SET random_page_cost = 1;
ALTER SYSTEM SET work_mem = '32MB';
ALTER SYSTEM SET maintenance_work_mem = '256MB';
ALTER SYSTEM SET max_wal_size = '2GB';
SELECT pg_reload_conf();
SQL

expected="autovacuum=off,checkpoint_timeout=3600,fsync=off,full_page_writes=off,jit=off,maintenance_work_mem=262144,max_wal_size=2048,random_page_cost=1,synchronous_commit=off,work_mem=32768"

for _ in {1..20}; do
    actual=$(query "SELECT string_agg(name || '=' || setting, ',' ORDER BY name) FROM pg_settings WHERE name IN ('autovacuum','checkpoint_timeout','fsync','full_page_writes','jit','maintenance_work_mem','max_wal_size','random_page_cost','synchronous_commit','work_mem')")
    if [[ "$actual" == "$expected" ]]; then
        echo "Ephemeral PostgreSQL settings: $actual"
        exit 0
    fi
    sleep 0.25
done
echo "PostgreSQL did not apply CI settings: $actual" >&2
exit 1
