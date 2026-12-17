#!/usr/bin/env bash
set -euo pipefail

test "$GITHUB_ACTIONS" = true
test "$APP_ENV" = testing
test "$DB_HOST" = 127.0.0.1
test "$PGHOST" = 127.0.0.1
test "$DB_DATABASE" = ilmu360_discovery_benchmark
test "$DB_USERNAME" = postgres
test "$TIER" = baseline || test "$TIER" = growth
test -f "$RUNNER_TEMP/discovery/fixture.json"

restored=ilmu360_discovery_restore
snapshot="$RUNNER_TEMP/discovery"

docker exec "$POSTGRES_CONTAINER" createdb --username=postgres --template=template0 "$restored"

cleanup() {
    docker exec "$POSTGRES_CONTAINER" dropdb --username=postgres --if-exists "$restored"
}
trap cleanup EXIT

docker exec "$POSTGRES_CONTAINER" pg_dump --username=postgres --dbname="$DB_DATABASE" --format=custom --no-owner --no-privileges \
    | docker exec -i "$POSTGRES_CONTAINER" pg_restore --username=postgres --dbname="$restored" --single-transaction --exit-on-error --no-owner --no-privileges

counts='SELECT jsonb_build_object(
    '\''events'\'', (SELECT count(*) FROM events),
    '\''occurrences'\'', (SELECT count(*) FROM event_occurrences),
    '\''institutions'\'', (SELECT count(*) FROM institutions),
    '\''persons'\'', (SELECT count(*) FROM persons),
    '\''references'\'', (SELECT count(*) FROM "references"),
    '\''venues'\'', (SELECT count(*) FROM venues),
    '\''addresses'\'', (SELECT count(*) FROM addresses),
    '\''event_involvements'\'', (SELECT count(*) FROM event_involvements),
    '\''event_references'\'', (SELECT count(*) FROM event_references)
);'

docker exec "$POSTGRES_CONTAINER" psql --no-psqlrc --username=postgres --dbname="$DB_DATABASE" --set=ON_ERROR_STOP=1 --tuples-only --no-align --command="$counts" > "$snapshot/backup-source-counts.json"
docker exec "$POSTGRES_CONTAINER" psql --no-psqlrc --username=postgres --dbname="$restored" --set=ON_ERROR_STOP=1 --tuples-only --no-align --command="$counts" > "$snapshot/backup-restored-counts.json"

diff -u "$snapshot/backup-source-counts.json" "$snapshot/backup-restored-counts.json"
DB_DATABASE="$restored" php artisan discovery:verify-database --no-interaction
