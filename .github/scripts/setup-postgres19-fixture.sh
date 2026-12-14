#!/usr/bin/env bash
set -euo pipefail

bin=/usr/lib/postgresql/19/bin

if [[ ! -x "$bin/postgres" || ! -x "$bin/pg_ctl" || ! -x "$bin/initdb" || ! -x "$bin/psql" || ! -x "$bin/createdb" || ! -f /usr/share/postgresql/19/extension/postgis.control ]]; then
    source_dir=$(mktemp -d)
    trap 'rm -rf "$source_dir"' EXIT
    chmod 0755 "$source_dir"

    for source in /etc/apt/sources.list.d/ubuntu.sources /etc/apt/sources.list.d/ubuntu.list; do
        if [[ -f "$source" ]]; then
            cp "$source" "$source_dir/"
        fi
    done

    apt_options=(-o "Dir::Etc::sourceparts=$source_dir" -o Acquire::Retries=3)
    if [[ -f "$source_dir/ubuntu.sources" || -f "$source_dir/ubuntu.list" ]]; then
        apt_options+=(-o Dir::Etc::sourcelist=/dev/null)
    fi
    sudo apt-get "${apt_options[@]}" update -qq

    if ! apt-cache "${apt_options[@]}" show postgresql-19 >/dev/null 2>&1 \
        || ! apt-cache "${apt_options[@]}" show postgresql-client-19 >/dev/null 2>&1 \
        || ! apt-cache "${apt_options[@]}" show postgresql-19-postgis-3 >/dev/null 2>&1; then
        . /etc/os-release
        sudo install -d -m 0755 /usr/share/keyrings
        curl --fail --silent --show-error --location https://www.postgresql.org/media/keys/ACCC4CF8.asc \
            | sudo tee /usr/share/keyrings/ilmu360-postgresql.asc >/dev/null
        printf 'deb [signed-by=/usr/share/keyrings/ilmu360-postgresql.asc] https://apt.postgresql.org/pub/repos/apt %s-pgdg main\n' "$VERSION_CODENAME" \
            > "$source_dir/ilmu360-postgresql.list"
        sudo apt-get "${apt_options[@]}" update -qq
    fi

    sudo DEBIAN_FRONTEND=noninteractive apt-get "${apt_options[@]}" install -y --no-install-recommends postgresql-19 postgresql-client-19 postgresql-19-postgis-3
fi

test -f /usr/share/postgresql/19/extension/postgis.control

for binary in postgres pg_ctl initdb psql createdb; do
    version=$("$bin/$binary" --version)
    if [[ ! "$version" =~ PostgreSQL\)\ 19\. ]]; then
        echo "Expected PostgreSQL 19 $binary; got $version" >&2
        exit 1
    fi
    printf '%s\n' "$version"
done

printf 'ILMU360_PG19_BIN_DIR=%s\n' "$bin" >> "${GITHUB_ENV:?GitHub Actions environment file is required}"
