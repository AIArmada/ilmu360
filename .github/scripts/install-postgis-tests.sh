#!/usr/bin/env bash
set -euo pipefail

container="${POSTGRES_CONTAINER:?PostgreSQL service container is required}"
docker exec --user root "$container" sh -ec 'if [ ! -f /usr/share/postgresql/19/extension/postgis.control ]; then apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends postgresql-19-postgis-3; fi; test -f /usr/share/postgresql/19/extension/postgis.control'
