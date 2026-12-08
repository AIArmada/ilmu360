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

ROLLBACK;
