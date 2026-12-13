#!/bin/sh
set -eu

ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd -P)

fail() {
    printf '%s\n' "$1" >&2
    exit 1
}

[ -d "$ROOT/../commerce" ] || fail "Commerce sibling directory is missing."
COMMERCE_DIR=$(CDPATH= cd -- "$ROOT/../commerce" && pwd -P)
REVISION=$(cat "$ROOT/.github/commerce-revision")

case "$REVISION" in
    *[!0-9a-f]*|'') fail "Invalid Commerce revision pin." ;;
esac
[ "${#REVISION}" -eq 40 ] || fail "Invalid Commerce revision pin."

TOP=$(git -C "$COMMERCE_DIR" rev-parse --show-toplevel)
[ "$TOP" = "$COMMERCE_DIR" ] || fail "Commerce is not a standalone checkout."
ACTUAL=$(git -C "$COMMERCE_DIR" rev-parse HEAD)
[ "$ACTUAL" = "$REVISION" ] || fail "Commerce checkout mismatch: expected $REVISION, found $ACTUAL."

CHANGES=$(git -C "$COMMERCE_DIR" status --porcelain --untracked-files=normal)
[ -z "$CHANGES" ] || fail "Commerce checkout contains local changes."
[ -f "$COMMERCE_DIR/packages/commerce-support/composer.json" ] || fail "Commerce package tree is missing."

printf 'Verified Commerce checkout: %s\n' "$REVISION"
