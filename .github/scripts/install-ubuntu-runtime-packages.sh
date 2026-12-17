#!/usr/bin/env bash
set -euo pipefail

test "$#" -gt 0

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

if [[ "$#" -eq 1 && "$1" == --playwright-chromium ]]; then
    node_path=$(command -v node)
    playwright_cli="$PWD/node_modules/playwright/cli.js"
    test -f "$playwright_cli"

    apt_config="$source_dir/playwright-apt.conf"
    printf 'Dir::Etc::sourceparts "%s";\nAcquire::Retries "3";\n' "$source_dir" > "$apt_config"
    if [[ -f "$source_dir/ubuntu.sources" || -f "$source_dir/ubuntu.list" ]]; then
        printf 'Dir::Etc::sourcelist "/dev/null";\n' >> "$apt_config"
    fi
    chmod 0644 "$apt_config"

    sudo env APT_CONFIG="$apt_config" DEBIAN_FRONTEND=noninteractive "$node_path" "$playwright_cli" install-deps chromium
    exit 0
fi

sudo apt-get "${apt_options[@]}" update -qq
sudo DEBIAN_FRONTEND=noninteractive apt-get "${apt_options[@]}" install -y --no-install-recommends "$@"
