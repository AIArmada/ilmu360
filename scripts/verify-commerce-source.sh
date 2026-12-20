#!/bin/sh
set -eu

ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd -P)

fail() {
    printf '%s\n' "$1" >&2
    exit 1
}

[ -d "$ROOT/../commerce" ] || fail "Commerce sibling directory is missing."
COMMERCE_DIR=$(CDPATH= cd -- "$ROOT/../commerce" && pwd -P)

TOP=$(git -C "$COMMERCE_DIR" rev-parse --show-toplevel)
[ "$TOP" = "$COMMERCE_DIR" ] || fail "Commerce is not a standalone checkout."

BRANCH=$(git -C "$COMMERCE_DIR" symbolic-ref --quiet --short HEAD || true)
[ "$BRANCH" = "main" ] || fail "Commerce checkout must be on the main branch."

EXPECTED=${COMMERCE_REVISION:-}
if [ -z "$EXPECTED" ]; then
    EXPECTED=$(git -C "$COMMERCE_DIR" ls-remote origin refs/heads/main 2>/dev/null | awk 'NR==1 {print $1}') || true
fi
case "$EXPECTED" in
    *[!0-9a-f]*|'') fail "Could not resolve the current Commerce main revision." ;;
esac
[ "${#EXPECTED}" -eq 40 ] || fail "Could not resolve the current Commerce main revision."

ACTUAL=$(git -C "$COMMERCE_DIR" rev-parse HEAD)
[ "$ACTUAL" = "$EXPECTED" ] || fail "Commerce checkout mismatch: expected $EXPECTED, found $ACTUAL."

CHANGES=$(git -C "$COMMERCE_DIR" status --porcelain --untracked-files=normal)
[ -z "$CHANGES" ] || fail "Commerce checkout contains local changes."
[ -f "$COMMERCE_DIR/packages/commerce-support/composer.json" ] || fail "Commerce package tree is missing."

printf 'Verified Commerce checkout: %s\n' "$ACTUAL"
