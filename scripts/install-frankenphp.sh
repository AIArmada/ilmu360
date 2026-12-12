#!/bin/sh
set -eu

REPO_ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
cd "$REPO_ROOT"

BINARY="$REPO_ROOT/frankenphp"

if ! getconf GNU_LIBC_VERSION >/dev/null 2>&1; then
    echo "FrankenPHP deployment requires glibc." >&2
    exit 1
fi

case "$(uname -m)" in
    x86_64) ASSET=frankenphp-linux-x86_64-gnu ;;
    aarch64|arm64) ASSET=frankenphp-linux-aarch64-gnu ;;
    *)
        echo "Unsupported architecture: $(uname -m)" >&2
        exit 1
        ;;
esac

set --
if [ -n "${FRANKENPHP_RELEASE_API_TOKEN:-}" ]; then
    set -- -H "Authorization: Bearer $FRANKENPHP_RELEASE_API_TOKEN"
fi
RELEASE=$(curl -fsSL --retry 3 --connect-timeout 15 --max-time 60 \
    -H 'Accept: application/vnd.github+json' "$@" \
    'https://api.github.com/repos/php/frankenphp/releases/latest')
METADATA=$(printf '%s' "$RELEASE" | php -r '
    $release = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $tag = $release["tag_name"] ?? "";
    if (($release["draft"] ?? true) || ($release["prerelease"] ?? true) || !preg_match("/\\Av[0-9]+\\.[0-9]+\\.[0-9]+\\z/", $tag)) {
        fwrite(STDERR, "Invalid stable FrankenPHP release.\n");
        exit(1);
    }
    foreach ($release["assets"] ?? [] as $asset) {
        if (($asset["name"] ?? "") !== $argv[1]) {
            continue;
        }
        $digest = $asset["digest"] ?? "";
        if (!preg_match("/\\Asha256:([a-f0-9]{64})\\z/", $digest, $matches)) {
            break;
        }
        echo $tag, " ", $matches[1], PHP_EOL;
        exit(0);
    }
    fwrite(STDERR, "No verified FrankenPHP asset digest available.\n");
    exit(1);
' -- "$ASSET")
read -r VERSION EXPECTED_SHA256 <<EOF
$METADATA
EOF

verify_runtime() {
    VERSION_OUTPUT=$("$1" version) || return 1
    printf '%s\n' "$VERSION_OUTPUT" | grep -Fq "FrankenPHP $VERSION " || return 1
    printf '%s\n' "$VERSION_OUTPUT" | grep -Eq 'PHP 8\.6\.[0-9]+([[:space:]]|$)'
}

if [ -x "$BINARY" ] && printf '%s  %s\n' "$EXPECTED_SHA256" "$BINARY" | sha256sum --check --status && verify_runtime "$BINARY"; then
    echo "Latest FrankenPHP $VERSION is installed and verified."
    exit 0
fi

TMP=$(mktemp "$REPO_ROOT/.frankenphp.XXXXXX")
trap 'rm -f "$TMP"' EXIT
trap 'exit 1' HUP INT TERM

echo "==> Downloading latest stable FrankenPHP $VERSION ($ASSET)"
curl -fL --retry 3 --connect-timeout 15 --max-time 600 \
    "https://github.com/php/frankenphp/releases/download/$VERSION/$ASSET" \
    -o "$TMP"

if ! printf '%s  %s\n' "$EXPECTED_SHA256" "$TMP" | sha256sum --check --status; then
    echo "FrankenPHP release digest mismatch; refusing installation." >&2
    exit 1
fi

chmod 0755 "$TMP"
if ! verify_runtime "$TMP"; then
    echo "FrankenPHP must match $VERSION and embed PHP 8.6." >&2
    exit 1
fi

mv -f "$TMP" "$BINARY"
echo "Installed verified FrankenPHP $VERSION."
"$BINARY" version
