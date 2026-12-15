#!/usr/bin/env bash
set -euo pipefail

test "$#" -gt 0

if [[ "$#" -eq 1 && "$1" == --playwright-chromium ]]; then
    dependency_plan=$(npx playwright install-deps --dry-run chromium)
    packages=$(python3 -c '
import re
import sys
plan = sys.stdin.read()
matches = re.findall(r"apt-get install -y --no-install-recommends ([a-zA-Z0-9.+: -]+)", plan)
if len(matches) != 1:
    raise SystemExit("Unrecognized Playwright Chromium dependency plan")
packages = matches[0].split()
if not packages or any(not re.fullmatch(r"[a-z0-9][a-z0-9.+:-]*", name) for name in packages):
    raise SystemExit("Invalid Playwright Chromium dependency names")
print("\n".join(packages))
' <<< "$dependency_plan")
    mapfile -t chromium_packages <<< "$packages"
    set -- "${chromium_packages[@]}"
fi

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
