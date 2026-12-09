#!/usr/bin/env bash
set -euo pipefail

bin=/usr/lib/postgresql/19/bin

if [[ ! -x "$bin/postgres" || ! -x "$bin/pg_ctl" || ! -x "$bin/initdb" || ! -x "$bin/psql" || ! -x "$bin/createdb" ]]; then
    sudo apt-get update -qq

    if ! apt-cache show postgresql-19 >/dev/null 2>&1; then
        . /etc/os-release
        sudo install -d -m 0755 /usr/share/keyrings
        curl --fail --silent --show-error --location https://www.postgresql.org/media/keys/ACCC4CF8.asc \
            | sudo tee /usr/share/keyrings/ilmu360-postgresql.asc >/dev/null
        printf 'deb [signed-by=/usr/share/keyrings/ilmu360-postgresql.asc] https://apt.postgresql.org/pub/repos/apt %s-pgdg main\n' "$VERSION_CODENAME" \
            | sudo tee /etc/apt/sources.list.d/ilmu360-postgresql.list >/dev/null
        sudo apt-get update -qq
    fi

    sudo DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends postgresql-19 postgresql-client-19
fi

if [[ "${ADDRESSING_SPATIAL_POSTGIS:-}" == true && ! -f /usr/share/postgresql/19/extension/postgis.control ]]; then
    sudo apt-get update -qq
    sudo DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends postgresql-19-postgis-3
fi

for binary in postgres pg_ctl initdb psql createdb; do
    version=$("$bin/$binary" --version)
    if [[ ! "$version" =~ PostgreSQL\)\ 19\. ]]; then
        echo "Expected PostgreSQL 19 $binary; got $version" >&2
        exit 1
    fi
    printf '%s\n' "$version"
done

printf 'ILMU360_PG19_BIN_DIR=%s\n' "$bin" >> "${GITHUB_ENV:?GitHub Actions environment file is required}"
