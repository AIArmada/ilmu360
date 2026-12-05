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
