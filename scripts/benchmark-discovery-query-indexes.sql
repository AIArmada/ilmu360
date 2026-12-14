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

\echo Strict fuzzy score scan versus indexable strict-word candidate predicate
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT id FROM events WHERE strict_word_similarity('magrib', lower(title)) >= 0.25;

SET LOCAL pg_trgm.strict_word_similarity_threshold = 0.249999;
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT id FROM events WHERE lower(title) %>> 'magrib'
    AND strict_word_similarity('magrib', lower(title)) >= 0.25;

DO $parity$
DECLARE
    term text;
    threshold real;
    difference bigint;
BEGIN
    FOR term, threshold IN SELECT * FROM (VALUES
        ('magrib', 0.25::real), ('kuliah magrib', 0.5::real),
        ('تفسير', 0.25::real), ('مجليس علمو', 0.5::real),
        ('ahmda', 0.25::real), ('zzzzzzz', 0.25::real)
    ) AS terms(term, threshold)
    LOOP
        PERFORM set_config('pg_trgm.strict_word_similarity_threshold', (threshold::double precision - 0.000001)::text, true);
        SELECT count(*) INTO difference FROM events
        WHERE strict_word_similarity(term, lower(title)) >= threshold
          AND NOT (lower(title) %>> term);
        IF difference <> 0 THEN
            RAISE EXCEPTION 'Indexed fuzzy candidate predicate lost % eligible results for %', difference, term;
        END IF;
        RAISE NOTICE 'Fuzzy parity for % at %', term, threshold;
    END LOOP;
END
$parity$;

\echo Populate representative session and occurrence-location rows only inside the rolled-back index experiment
CREATE TEMP TABLE discovery_experiment_occurrences ON COMMIT DROP AS
SELECT id, event_id, title, starts_at, ends_at, status, visibility, delivery_mode, timezone
FROM (
    SELECT o.*, row_number() OVER (ORDER BY o.id) AS sample_rank FROM event_occurrences o
    WHERE o.starts_at IS NOT NULL AND o.status IN ('published','completed') AND o.visibility = 'public'
) sampled
WHERE sample_rank % 5 = 0;

INSERT INTO event_sessions (id, event_id, event_occurrence_id, title, starts_at, ends_at, timezone, status, visibility, delivery_mode, sort_order, created_at, updated_at)
SELECT uuidv7(), event_id, id, title, starts_at, ends_at, timezone, status, visibility, delivery_mode, 0, now(), now()
FROM discovery_experiment_occurrences;

INSERT INTO event_locations (id, event_id, event_occurrence_id, location_role, venue_id, visibility, status, sort_order, created_at, updated_at)
SELECT uuidv7(), o.event_id, o.id, role.name, e.default_venue_id, 'public', 'active', role.priority, now(), now()
FROM discovery_experiment_occurrences o
JOIN events e ON e.id = o.event_id
JOIN venues v ON v.id = e.default_venue_id
CROSS JOIN (VALUES ('primary', 0), ('additional', 1)) AS role(name, priority);

DO $fixture$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM event_sessions WHERE title ILIKE '%تفسير%')
        OR NOT EXISTS (SELECT 1 FROM event_locations WHERE event_occurrence_id IS NOT NULL AND venue_id IS NOT NULL) THEN
        RAISE EXCEPTION 'Representative session and occurrence-location index fixtures are required';
    END IF;
END
$fixture$;
ANALYZE event_sessions;
ANALYZE event_locations;

SELECT (SELECT count(*) FROM event_sessions) AS experiment_session_count,
    (SELECT count(*) FROM event_locations WHERE event_occurrence_id IS NOT NULL) AS experiment_occurrence_location_count;

\echo Direct title search, effective occurrence end, and selected location before index experiments
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT id FROM events WHERE title ILIKE '%kuliah%' OR title ILIKE '%maghrib%';
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT event_id FROM event_occurrences WHERE title ILIKE '%مجليس علمو%'
    AND visibility IN ('public','unlisted') AND status IN ('published','completed','scheduled','live','delayed','postponed','rescheduled','cancelled');
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT event_id FROM event_sessions WHERE title ILIKE '%تفسير%'
    AND visibility IN ('public','unlisted') AND status IN ('published','completed','scheduled','live','delayed','postponed','rescheduled','cancelled');
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT count(*) FROM event_occurrences WHERE starts_at IS NOT NULL
    AND visibility IN ('public','unlisted') AND status IN ('published','completed','scheduled','live','delayed','postponed','rescheduled','cancelled')
    AND coalesce(ends_at, starts_at) >= now();
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT DISTINCT ON (event_id) event_id, id, venue_id FROM event_locations
    WHERE event_occurrence_id IS NULL AND event_session_id IS NULL AND location_role = 'primary'
    ORDER BY event_id, sort_order, created_at, id;
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT DISTINCT ON (event_id, event_occurrence_id) event_id, event_occurrence_id, venue_id FROM event_locations
    WHERE event_occurrence_id IS NOT NULL AND event_session_id IS NULL AND status = 'active' AND visibility = 'public' AND venue_id IS NOT NULL
    ORDER BY event_id, event_occurrence_id, CASE WHEN location_role = 'primary' THEN 0 ELSE 1 END, sort_order, created_at, id;

SAVEPOINT before_index_writes;
EXPLAIN (ANALYZE, BUFFERS, WAL, FORMAT JSON)
UPDATE events SET title = title || ' experiment' WHERE id IN (SELECT id FROM events ORDER BY id LIMIT 1000);
EXPLAIN (ANALYZE, BUFFERS, WAL, FORMAT JSON)
UPDATE event_occurrences SET title = title || ' experiment' WHERE id IN (SELECT id FROM event_occurrences ORDER BY id LIMIT 1000);
EXPLAIN (ANALYZE, BUFFERS, WAL, FORMAT JSON)
UPDATE event_sessions SET title = title || ' experiment' WHERE id IN (SELECT id FROM event_sessions ORDER BY id LIMIT 1000);
EXPLAIN (ANALYZE, BUFFERS, WAL, FORMAT JSON)
UPDATE event_locations SET sort_order = sort_order + 1 WHERE id IN (SELECT id FROM event_locations ORDER BY id LIMIT 1000);
ROLLBACK TO SAVEPOINT before_index_writes;
RELEASE SAVEPOINT before_index_writes;

\echo Candidate search and selection index construction and storage
CREATE INDEX discovery_experiment_events_title ON events USING gin (title gin_trgm_ops);
CREATE INDEX discovery_experiment_occ_title ON event_occurrences USING gin (title gin_trgm_ops);
CREATE INDEX discovery_experiment_session_title ON event_sessions USING gin (title gin_trgm_ops);
CREATE INDEX discovery_experiment_occ_end ON event_occurrences ((coalesce(ends_at, starts_at))) WHERE starts_at IS NOT NULL;
CREATE INDEX discovery_experiment_location_parent ON event_locations (event_id, sort_order, created_at, id) INCLUDE (venue_id)
    WHERE event_occurrence_id IS NULL AND event_session_id IS NULL AND location_role = 'primary';
CREATE INDEX discovery_experiment_location_occ ON event_locations (event_id, event_occurrence_id, (CASE WHEN location_role = 'primary' THEN 0 ELSE 1 END), sort_order, created_at, id) INCLUDE (venue_id)
    WHERE event_occurrence_id IS NOT NULL AND event_session_id IS NULL AND status = 'active' AND visibility = 'public' AND venue_id IS NOT NULL;

SELECT relname, pg_relation_size(oid) AS bytes FROM pg_class WHERE relname LIKE 'discovery_experiment_%' ORDER BY relname;

\echo Identical search and selection with experimental indexes
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT id FROM events WHERE title ILIKE '%kuliah%' OR title ILIKE '%maghrib%';
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT event_id FROM event_occurrences WHERE title ILIKE '%مجليس علمو%'
    AND visibility IN ('public','unlisted') AND status IN ('published','completed','scheduled','live','delayed','postponed','rescheduled','cancelled');
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT event_id FROM event_sessions WHERE title ILIKE '%تفسير%'
    AND visibility IN ('public','unlisted') AND status IN ('published','completed','scheduled','live','delayed','postponed','rescheduled','cancelled');
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT count(*) FROM event_occurrences WHERE starts_at IS NOT NULL
    AND visibility IN ('public','unlisted') AND status IN ('published','completed','scheduled','live','delayed','postponed','rescheduled','cancelled')
    AND coalesce(ends_at, starts_at) >= now();
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT DISTINCT ON (event_id) event_id, id, venue_id FROM event_locations
    WHERE event_occurrence_id IS NULL AND event_session_id IS NULL AND location_role = 'primary'
    ORDER BY event_id, sort_order, created_at, id;
EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)
SELECT DISTINCT ON (event_id, event_occurrence_id) event_id, event_occurrence_id, venue_id FROM event_locations
    WHERE event_occurrence_id IS NOT NULL AND event_session_id IS NULL AND status = 'active' AND visibility = 'public' AND venue_id IS NOT NULL
    ORDER BY event_id, event_occurrence_id, CASE WHEN location_role = 'primary' THEN 0 ELSE 1 END, sort_order, created_at, id;

SAVEPOINT after_index_writes;
EXPLAIN (ANALYZE, BUFFERS, WAL, FORMAT JSON)
UPDATE events SET title = title || ' experiment' WHERE id IN (SELECT id FROM events ORDER BY id LIMIT 1000);
EXPLAIN (ANALYZE, BUFFERS, WAL, FORMAT JSON)
UPDATE event_occurrences SET title = title || ' experiment' WHERE id IN (SELECT id FROM event_occurrences ORDER BY id LIMIT 1000);
EXPLAIN (ANALYZE, BUFFERS, WAL, FORMAT JSON)
UPDATE event_sessions SET title = title || ' experiment' WHERE id IN (SELECT id FROM event_sessions ORDER BY id LIMIT 1000);
EXPLAIN (ANALYZE, BUFFERS, WAL, FORMAT JSON)
UPDATE event_locations SET sort_order = sort_order + 1 WHERE id IN (SELECT id FROM event_locations ORDER BY id LIMIT 1000);
ROLLBACK TO SAVEPOINT after_index_writes;
RELEASE SAVEPOINT after_index_writes;

ROLLBACK;
