#!/bin/sh
set -eu

ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd -P)
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT HUP INT TERM

mkdir -p "$TMP/app/scripts" "$TMP/app/.github" "$TMP/commerce/packages/commerce-support"
cp "$ROOT/scripts/verify-commerce-source.sh" "$TMP/app/scripts/"
printf '{}\n' > "$TMP/commerce/packages/commerce-support/composer.json"
git init -q --bare "$TMP/commerce-origin.git"
git -C "$TMP/commerce" init -q --initial-branch=main
git -C "$TMP/commerce" add .
git -C "$TMP/commerce" -c user.name=Test -c user.email=test@example.invalid commit -qm fixture
git -C "$TMP/commerce" remote add origin "$TMP/commerce-origin.git"
git -C "$TMP/commerce" push -q origin main

verify() {
    sh "$TMP/app/scripts/verify-commerce-source.sh"
}

reject() {
    EXPECTED=$1
    EXPECTED_REVISION=${2:-}
    if OUTPUT=$( (export COMMERCE_REVISION="$EXPECTED_REVISION"; verify) 2>&1 ); then
        printf 'Expected rejection: %s\n' "$EXPECTED" >&2
        exit 1
    fi
    printf '%s\n' "$OUTPUT" | grep -F "$EXPECTED"
}

verify
reject 'Commerce checkout mismatch' "$(printf '%040d' 0)"
reject 'Could not resolve the current Commerce main revision.' 'invalid'
printf 'dirty\n' >> "$TMP/commerce/packages/commerce-support/composer.json"
reject 'Commerce checkout contains local changes'
git -C "$TMP/commerce" restore .
touch "$TMP/commerce/untracked.php"
reject 'Commerce checkout contains local changes'
rm "$TMP/commerce/untracked.php"
verify
mv "$TMP/commerce" "$TMP/commerce-away"
reject 'Commerce sibling directory is missing.'
mv "$TMP/commerce-away" "$TMP/commerce"
verify
