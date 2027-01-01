#!/bin/sh
# Applies this checkout's code changes to the self-managed staging vhost.
#
# The vhost is served by Octane/FrankenPHP on 127.0.0.1:8450 (nginx proxies to
# it), so deploy must reload Octane workers and Horizon after the caches change.
# The FrankenPHP config is tracked in scripts/frankenphp/Caddyfile and synced
# into storage because Octane reads it from there.
#
# Static assets are served straight from disk; run `npm run build` first when
# the change touches resources/.
#
# Usage: ./scripts/deploy.sh                 (or: composer deploy)
set -e

REPO_ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
cd "$REPO_ROOT"

if [ ! -f artisan ]; then
    echo "No artisan file in $REPO_ROOT — not a Laravel root." >&2
    exit 1
fi

echo "==> Verifying PHP 8.6 CLI and required runtime extensions"
php -r 'if (PHP_MAJOR_VERSION !== 8 || PHP_MINOR_VERSION !== 6 || !extension_loaded("pdo_pgsql") || !extension_loaded("redis")) { fwrite(STDERR, "PHP 8.6 with pdo_pgsql and redis is required.\n"); exit(1); }'
echo "==> Verifying the Commerce main source and installing locked dependencies"
sh scripts/verify-commerce-source.sh
composer validate --no-check-publish --no-check-all
composer install --no-interaction --no-progress --prefer-dist --no-scripts
php scripts/verify-commerce-install.php
composer check-platform-reqs

echo "==> Clearing stale package manifests and discovering installed packages"
rm -f bootstrap/cache/packages.php bootstrap/cache/services.php
php artisan config:clear --ansi
php artisan package:discover --ansi --no-interaction

echo "==> Validating provisioned Passport keys and application boot"
php artisan about --only=environment --ansi

echo "==> Ensuring the latest stable FrankenPHP binary"
FRANKENPHP_BEFORE=""
if [ -f "$REPO_ROOT/frankenphp" ]; then
    FRANKENPHP_BEFORE=$(sha256sum "$REPO_ROOT/frankenphp")
fi
sh "$REPO_ROOT/scripts/install-frankenphp.sh"
FRANKENPHP_AFTER=$(sha256sum "$REPO_ROOT/frankenphp")

CADDYFILE="storage/app/frankenphp/Caddyfile"
CADDYFILE_CHANGED=0
if [ ! -f "$CADDYFILE" ] || ! cmp -s "$REPO_ROOT/scripts/frankenphp/Caddyfile" "$CADDYFILE"; then
    cp "$REPO_ROOT/scripts/frankenphp/Caddyfile" "$CADDYFILE"
    CADDYFILE_CHANGED=1
fi

echo "==> Clearing Laravel caches"
php artisan optimize:clear --ansi

echo "==> Running database migrations"
php artisan migrate --force --ansi --no-interaction

echo "==> Synchronizing Authz catalog and panel permissions"
php artisan authz:sync --flush-cache --no-interaction --ansi
php artisan authz:discover --panel=admin --create --no-interaction --ansi
php artisan authz:discover --panel=urus --create --no-interaction --ansi

echo "==> Publishing Filament assets for the installed packages"
php artisan filament:assets --no-interaction --ansi

echo "==> Computing immutable API documentation release fingerprint"
SCRAMBLE_RELEASE_FINGERPRINT=$(php -r '$paths = ["app", "routes", "docs"]; $files = ["config/scramble.php", "composer.lock"]; foreach ($paths as $path) { foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $file) { if ($file->isFile() && in_array($file->getExtension(), ["php", "md"], true)) { $files[] = $file->getPathname(); } } } sort($files, SORT_STRING); $hash = hash_init("sha256"); foreach ($files as $file) { if (is_file($file)) { hash_update($hash, $file."\\0"); if (! hash_update_file($hash, $file)) { exit(1); } } } echo hash_final($hash);')
export SCRAMBLE_RELEASE_FINGERPRINT

echo "==> Rebuilding optimized caches (config, routes, events, views, Filament components)"
php artisan optimize --ansi
php artisan filament:optimize --ansi

if [ "$CADDYFILE_CHANGED" = "1" ] || [ "$FRANKENPHP_BEFORE" != "$FRANKENPHP_AFTER" ]; then
    echo "==> Restarting Octane for the updated FrankenPHP binary or config"
    php artisan octane:stop --no-interaction || true
else
    echo "==> Reloading Octane workers"
    php artisan octane:reload --no-interaction || true
fi

echo "==> Restarting Horizon workers"
php artisan horizon:terminate || true

echo "==> Done. Staging now serves the current working tree."
