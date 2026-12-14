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

sudo apt-get "${apt_options[@]}" update -qq
sudo DEBIAN_FRONTEND=noninteractive apt-get "${apt_options[@]}" install -y --no-install-recommends "$@"
