\set ON_ERROR_STOP on
\timing on
BEGIN;
SET LOCAL statement_timeout = '90s';
SET LOCAL lock_timeout = '5s';

DO $$
BEGIN
    IF current_database() <> 'ilmu360_discovery_benchmark'
        OR current_setting('server_version_num')::integer / 10000 <> 19 THEN
        RAISE EXCEPTION 'Disposable PostgreSQL 19 benchmark database required';
    END IF;
END
$$;

\echo Unindexed normalized institution ring
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT id FROM institutions WHERE status IN ('verified', 'pending')
ORDER BY (md5(id::text) COLLATE "C" < md5('discovery-rank-experiment')) ASC,
    md5(id::text) COLLATE "C", id LIMIT 12;

\echo Unindexed normalized speaker ring
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT id FROM persons WHERE status IN ('verified', 'pending') AND speaker_status = 'active'
ORDER BY (md5(id::text) COLLATE "C" < md5('discovery-rank-experiment')) ASC,
    md5(id::text) COLLATE "C", id LIMIT 12;

CREATE TEMP TABLE rank_write_institutions ON COMMIT DROP AS
SELECT n, uuidv7() AS id FROM generate_series(1, 1000) AS n;
CREATE TEMP TABLE rank_write_persons ON COMMIT DROP AS
SELECT n, uuidv7() AS id FROM generate_series(1, 1000) AS n;

\echo Unindexed insert and update costs, 1000 identical records per domain
SAVEPOINT rank_write_baseline;
EXPLAIN (ANALYZE, BUFFERS, WAL, FORMAT JSON)
INSERT INTO institutions (id, type, name, slug, status, created_at, updated_at)
SELECT id, 'masjid', 'Rank experiment institution ' || n, 'rank-experiment-institution-' || n,
    'verified', now(), now() FROM rank_write_institutions ORDER BY n;

EXPLAIN (ANALYZE, BUFFERS, WAL, FORMAT JSON)
INSERT INTO persons (id, name, searchable_name, slug, status, speaker_status, is_featured, published_at, created_at, updated_at)
SELECT id, 'Rank experiment person ' || n, 'rank experiment person ' || n, 'rank-experiment-person-' || n,
    'verified', 'active', false, now(), now(), now() FROM rank_write_persons ORDER BY n;

EXPLAIN (ANALYZE, BUFFERS, WAL, FORMAT JSON)
UPDATE institutions SET updated_at = now() + interval '1 second'
WHERE id IN (SELECT id FROM rank_write_institutions);

EXPLAIN (ANALYZE, BUFFERS, WAL, FORMAT JSON)
UPDATE persons SET status = 'pending', updated_at = now() + interval '1 second'
WHERE id IN (SELECT id FROM rank_write_persons);
ROLLBACK TO SAVEPOINT rank_write_baseline;
RELEASE SAVEPOINT rank_write_baseline;

\echo Candidate index build time and storage (rolled back)
CREATE INDEX discovery_experiment_institution_rank ON institutions ((md5(id::text) COLLATE "C"), id);
CREATE INDEX discovery_experiment_person_rank ON persons ((md5(id::text) COLLATE "C"), id);
SELECT pg_relation_size('discovery_experiment_institution_rank') AS institution_index_bytes,
    pg_relation_size('discovery_experiment_person_rank') AS person_index_bytes;

\echo Indexed institution ring, two bounded ranges in one selection
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT id FROM (
    (SELECT id, md5(id::text) COLLATE "C" AS rank, 0 AS segment FROM institutions
    WHERE status IN ('verified', 'pending') AND md5(id::text) COLLATE "C" >= md5('discovery-rank-experiment')
    ORDER BY rank, id LIMIT 12)
    UNION ALL
    (SELECT id, md5(id::text) COLLATE "C" AS rank, 1 AS segment FROM institutions
    WHERE status IN ('verified', 'pending') AND md5(id::text) COLLATE "C" < md5('discovery-rank-experiment')
    ORDER BY rank, id LIMIT 12)
) AS ranges ORDER BY segment, rank, id LIMIT 12;

\echo Indexed speaker ring, two bounded ranges in one selection
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT id FROM (
    (SELECT id, md5(id::text) COLLATE "C" AS rank, 0 AS segment FROM persons
    WHERE status IN ('verified', 'pending') AND speaker_status = 'active'
    AND md5(id::text) COLLATE "C" >= md5('discovery-rank-experiment')
    ORDER BY rank, id LIMIT 12)
    UNION ALL
    (SELECT id, md5(id::text) COLLATE "C" AS rank, 1 AS segment FROM persons
    WHERE status IN ('verified', 'pending') AND speaker_status = 'active'
    AND md5(id::text) COLLATE "C" < md5('discovery-rank-experiment')
    ORDER BY rank, id LIMIT 12)
) AS ranges ORDER BY segment, rank, id LIMIT 12;

\echo Indexed insert and update costs, same 1000 records per domain
SAVEPOINT rank_write_indexed;
EXPLAIN (ANALYZE, BUFFERS, WAL, FORMAT JSON)
INSERT INTO institutions (id, type, name, slug, status, created_at, updated_at)
SELECT id, 'masjid', 'Rank experiment institution ' || n, 'rank-experiment-institution-' || n,
    'verified', now(), now() FROM rank_write_institutions ORDER BY n;

EXPLAIN (ANALYZE, BUFFERS, WAL, FORMAT JSON)
INSERT INTO persons (id, name, searchable_name, slug, status, speaker_status, is_featured, published_at, created_at, updated_at)
SELECT id, 'Rank experiment person ' || n, 'rank experiment person ' || n, 'rank-experiment-person-' || n,
    'verified', 'active', false, now(), now(), now() FROM rank_write_persons ORDER BY n;

EXPLAIN (ANALYZE, BUFFERS, WAL, FORMAT JSON)
UPDATE institutions SET updated_at = now() + interval '1 second'
WHERE id IN (SELECT id FROM rank_write_institutions);

EXPLAIN (ANALYZE, BUFFERS, WAL, FORMAT JSON)
UPDATE persons SET status = 'pending', updated_at = now() + interval '1 second'
WHERE id IN (SELECT id FROM rank_write_persons);
ROLLBACK TO SAVEPOINT rank_write_indexed;
RELEASE SAVEPOINT rank_write_indexed;

\echo Verify filtered keyset traversal over both indexed rank ranges
DO $rank_traversal$
DECLARE
    domain record;
    pivot text := md5('discovery-rank-experiment');
    expected uuid[];
    actual uuid[];
    page_ids uuid[];
    last_rank text;
    last_id uuid;
    segment integer;
    comparator text;
BEGIN
    FOR domain IN
        SELECT * FROM (VALUES
            ('institutions', 'status = ''pending'''),
            ('persons', 'status IN (''verified'', ''pending'') AND speaker_status = ''active'' AND is_featured = true')
        ) AS domains(table_name, predicate)
    LOOP
        EXECUTE format(
            'SELECT array_agg(id ORDER BY (md5(id::text) COLLATE "C" < $1), md5(id::text) COLLATE "C", id) FROM %I WHERE %s',
            domain.table_name, domain.predicate
        ) INTO expected USING pivot;
        IF coalesce(cardinality(expected), 0) = 0 THEN
            RAISE EXCEPTION 'Missing sparse filter fixtures for %', domain.table_name;
        END IF;

        actual := ARRAY[]::uuid[];
        FOR segment IN 0..1 LOOP
            last_rank := NULL;
            last_id := NULL;
            comparator := CASE WHEN segment = 0 THEN '>=' ELSE '<' END;
            LOOP
                EXECUTE format(
                    'SELECT array_agg(id ORDER BY rank, id) FROM (
                        SELECT id, md5(id::text) COLLATE "C" AS rank FROM %I
                        WHERE %s AND md5(id::text) COLLATE "C" %s $1
                        AND ($2::text IS NULL OR (md5(id::text) COLLATE "C", id) > ($2::text COLLATE "C", $3::uuid))
                        ORDER BY rank, id LIMIT 128
                    ) AS page',
                    domain.table_name, domain.predicate, comparator
                ) INTO page_ids USING pivot, last_rank, last_id;

                EXIT WHEN coalesce(cardinality(page_ids), 0) = 0;
                actual := actual || page_ids;
                IF cardinality(actual) > cardinality(expected) THEN
                    RAISE EXCEPTION 'Rank traversal repeated records for %', domain.table_name;
                END IF;
                last_id := page_ids[cardinality(page_ids)];
                last_rank := md5(last_id::text);
            END LOOP;
        END LOOP;

        IF actual IS DISTINCT FROM expected THEN
            RAISE EXCEPTION 'Filtered rank traversal mismatch for %', domain.table_name;
        END IF;
        RAISE NOTICE '%: exact filtered traversal of % records', domain.table_name, cardinality(actual);
    END LOOP;
END
$rank_traversal$;

ROLLBACK;
