\set ON_ERROR_STOP on
BEGIN;
SET LOCAL TIME ZONE 'UTC';

DO $$
BEGIN
    IF current_database() <> 'ilmu360_discovery_benchmark'
        OR current_setting('server_version_num')::integer / 10000 <> 19
        OR (SELECT count(*) FROM pg_extension WHERE extname IN ('postgis', 'pg_trgm')) <> 2 THEN
        RAISE EXCEPTION 'An isolated PostgreSQL 19 discovery benchmark database with PostGIS and pg_trgm is required';
    END IF;
END
$$;

LOCK TABLE events, event_occurrences, institutions, persons, "references", venues IN ACCESS EXCLUSIVE MODE;

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM events)
        OR EXISTS (SELECT 1 FROM event_occurrences)
        OR EXISTS (SELECT 1 FROM institutions)
        OR EXISTS (SELECT 1 FROM persons)
        OR EXISTS (SELECT 1 FROM "references")
        OR EXISTS (SELECT 1 FROM venues) THEN
        RAISE EXCEPTION 'Discovery fixture target tables must be empty';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM countries WHERE iso2 = 'MY')
        OR NOT EXISTS (SELECT 1 FROM states s JOIN countries c ON c.id = s.country_id WHERE c.iso2 = 'MY' AND s.name = 'Selangor') THEN
        RAISE EXCEPTION 'Seed Malaysian geography before loading synthetic discovery fixtures';
    END IF;
END
$$;

CREATE TEMP TABLE fixture_settings ON COMMIT DROP AS
SELECT :'clock'::timestamptz AS anchor, :event_count::integer AS event_count,
    :institution_count::integer AS institution_count, :person_count::integer AS person_count,
    greatest(1, :institution_count::integer / 2) AS venue_count,
    greatest(4, :person_count::integer / 4) AS reference_count;

CREATE TEMP TABLE fixture_geography ON COMMIT DROP AS
SELECT c.id AS country_id,
    (SELECT s.id FROM states s WHERE s.country_id = c.id AND s.name = 'Selangor' LIMIT 1) AS urban_state,
    coalesce((SELECT s.id FROM states s WHERE s.country_id = c.id AND s.name = 'Pahang' LIMIT 1),
        (SELECT s.id FROM states s WHERE s.country_id = c.id AND s.name = 'Selangor' LIMIT 1)) AS rural_state
FROM countries c WHERE c.iso2 = 'MY';

CREATE TEMP TABLE fixture_institutions ON COMMIT DROP AS
SELECT n, uuidv7() AS id, uuidv7() AS address_id
FROM fixture_settings, generate_series(1, institution_count) AS n;
CREATE UNIQUE INDEX ON fixture_institutions (n);

CREATE TEMP TABLE fixture_venues ON COMMIT DROP AS
SELECT n, uuidv7() AS id, uuidv7() AS address_id
FROM fixture_settings, generate_series(1, venue_count) AS n;
CREATE UNIQUE INDEX ON fixture_venues (n);

CREATE TEMP TABLE fixture_persons ON COMMIT DROP AS
SELECT n, uuidv7() AS id
FROM fixture_settings, generate_series(1, person_count) AS n;
CREATE UNIQUE INDEX ON fixture_persons (n);

CREATE TEMP TABLE fixture_references ON COMMIT DROP AS
SELECT n, uuidv7() AS id
FROM fixture_settings, generate_series(1, reference_count) AS n;
CREATE UNIQUE INDEX ON fixture_references (n);

CREATE TEMP TABLE fixture_events ON COMMIT DROP AS
SELECT n, uuidv7() AS id,
    (ARRAY['Kuliah Maghrib', 'تفسير', 'مجليس علمو', 'Kuliah Fiqh', 'Tadabbur', 'Hadis Riyadhus Salihin'])[1 + n % 6] || ' ' || n AS title,
    CASE WHEN n % 10 = 0 THEN 'online' WHEN n % 10 = 1 THEN 'hybrid' ELSE 'in_person' END AS format,
    CASE WHEN n % 20 = 0 THEN 'draft' ELSE 'approved' END AS status,
    CASE WHEN n % 19 = 0 THEN 'private' ELSE 'public' END AS visibility
FROM fixture_settings, generate_series(1, event_count) AS n;
CREATE UNIQUE INDEX ON fixture_events (n);

INSERT INTO institutions (id, type, name, slug, status, created_at, updated_at)
SELECT id, 'masjid', CASE WHEN n % 17 = 0 THEN 'Masjid Seksyen 7 ' ELSE 'Masjid Sintetik ' END || n,
    'benchmark-institution-' || n, CASE WHEN n % 23 = 0 THEN 'pending' ELSE 'verified' END, anchor, anchor
FROM fixture_institutions CROSS JOIN fixture_settings;

INSERT INTO venues (id, name, slug, venue_type, status, visibility, created_at, updated_at)
SELECT id, 'Dewan Masjid Sintetik ' || n, 'benchmark-venue-' || n, 'dewan', 'verified',
    CASE WHEN n % 29 = 0 THEN 'private' ELSE 'public' END, anchor, anchor
FROM fixture_venues CROSS JOIN fixture_settings;

INSERT INTO addresses (id, country_id, country_code, state_id, latitude, longitude, created_at, updated_at)
SELECT address_id, country_id, 'MY', CASE WHEN n % 10 < 8 THEN urban_state ELSE rural_state END,
    CASE WHEN n % 13 = 0 THEN NULL WHEN n % 10 < 8 THEN 3.0 + (n % 300) / 1000.0 ELSE 4.2 + (n % 300) / 1000.0 END,
    CASE WHEN n % 13 = 0 THEN NULL WHEN n % 10 < 8 THEN 101.4 + (n % 300) / 1000.0 ELSE 102.4 + (n % 300) / 1000.0 END,
    anchor, anchor
FROM (SELECT n, address_id FROM fixture_institutions UNION ALL SELECT n, address_id FROM fixture_venues) a
CROSS JOIN fixture_geography CROSS JOIN fixture_settings;

INSERT INTO addressables (id, address_id, addressable_type, addressable_id, type, is_primary, created_at, updated_at)
SELECT uuidv7(), address_id, kind, id, 'primary', true, anchor, anchor
FROM (SELECT id, address_id, 'institution' AS kind FROM fixture_institutions
    UNION ALL SELECT id, address_id, 'venue' FROM fixture_venues) a CROSS JOIN fixture_settings;

INSERT INTO persons (id, name, searchable_name, slug, status, speaker_status, is_featured, published_at, created_at, updated_at)
SELECT id, CASE WHEN n % 23 = 0 THEN 'Ustaz Azhar Sintetik ' ELSE 'Penceramah Sintetik ' END || n,
    lower(CASE WHEN n % 23 = 0 THEN 'Ustaz Azhar Sintetik ' ELSE 'Penceramah Sintetik ' END || n),
    'benchmark-person-' || n, CASE WHEN n % 31 = 0 THEN 'rejected' ELSE 'verified' END,
    'active', n % 97 = 0, anchor, anchor, anchor
FROM fixture_persons CROSS JOIN fixture_settings;

INSERT INTO person_search_terms (id, person_id, term)
SELECT uuidv7(), p.id, term
FROM fixture_persons p
CROSS JOIN LATERAL unnest(CASE WHEN p.n % 23 = 0 THEN ARRAY['ustaz','azhar','sintetik',p.n::text]
    ELSE ARRAY['penceramah','sintetik',p.n::text] END) AS term;

INSERT INTO "references" (id, type, record_kind, edition_number, parent_id, status, title, slug, published_at, created_at, updated_at)
SELECT r.id, 'book', CASE WHEN (r.n - 1) % 4 = 0 THEN 'work' ELSE 'edition' END,
    CASE WHEN (r.n - 1) % 4 = 0 THEN NULL ELSE (r.n - 1) % 4 END,
    CASE WHEN (r.n - 1) % 4 = 0 THEN NULL ELSE root.id END, 'verified',
    CASE WHEN r.n % 7 = 0 THEN 'Riyadhus Salihin ' ELSE 'Kitab Sintetik ' END || r.n,
    'benchmark-reference-' || r.n, anchor, anchor, anchor
FROM fixture_references r JOIN fixture_references root ON root.n = ((r.n - 1) / 4) * 4 + 1
CROSS JOIN fixture_settings;

INSERT INTO reference_contributors (id, reference_id, contributor_type, contributor_id, role, created_at, updated_at)
SELECT uuidv7(), r.id, 'person', p.id, 'author', anchor, anchor
FROM fixture_references r CROSS JOIN fixture_settings
JOIN fixture_persons p ON p.n = 1 + (r.n - 1) % person_count
WHERE (r.n - 1) % 4 = 0;

INSERT INTO events (id, title, slug, status, visibility, delivery_mode, timezone, institution_id, default_venue_id, schedule_kind, published_at, metadata, created_at, updated_at)
SELECT e.id, e.title, 'benchmark-event-' || e.n, e.status, e.visibility, e.format, 'Asia/Kuala_Lumpur',
    CASE WHEN e.format = 'online' THEN NULL ELSE i.id END,
    CASE WHEN e.format = 'online' OR e.n % 3 <> 0 THEN NULL ELSE v.id END,
    'custom_chain', CASE WHEN e.status = 'approved' THEN anchor - interval '60 days' ELSE NULL END,
    jsonb_build_object('public_submission_group', jsonb_build_object('key', 'benchmark-' || e.n)), anchor, anchor
FROM fixture_events e CROSS JOIN fixture_settings
JOIN fixture_institutions i ON i.n = 1 + CASE WHEN e.n % 10 < 8 THEN (e.n - 1) % greatest(1, institution_count / 10) ELSE (e.n - 1) % institution_count END
JOIN fixture_venues v ON v.n = 1 + (e.n - 1) % venue_count;

INSERT INTO event_occurrences (id, event_id, title, starts_at, ends_at, timezone, status, visibility, delivery_mode, is_featured, published_at, created_at, updated_at)
SELECT uuidv7(), e.id, e.title, starts_at, starts_at + interval '90 minutes', 'Asia/Kuala_Lumpur',
    CASE WHEN e.status = 'draft' THEN 'draft' WHEN starts_at < anchor THEN 'completed' ELSE 'published' END,
    e.visibility, e.format, e.n % 97 = 0, CASE WHEN e.status = 'approved' THEN anchor - interval '60 days' ELSE NULL END, anchor, anchor
FROM fixture_events e CROSS JOIN fixture_settings CROSS JOIN generate_series(0, 4) AS week
CROSS JOIN LATERAL (SELECT date_trunc('day', anchor) + make_interval(days => (e.n % 57) - 42 + 7 * week, hours => 11 + e.n % 9) AS starts_at) occurrence;

INSERT INTO event_locations (id, event_id, location_role, venue_id, visibility, status, created_at, updated_at)
SELECT uuidv7(), e.id, 'primary', v.id, 'public', 'active', anchor, anchor
FROM fixture_events e CROSS JOIN fixture_settings
JOIN fixture_venues v ON v.n = 1 + (e.n - 1) % venue_count
WHERE e.format <> 'online' AND e.n % 3 = 1;

CREATE TEMP TABLE fixture_occurrence_details ON COMMIT DROP AS
SELECT o.id, o.event_id, e.n, o.starts_at, o.ends_at, o.status, o.visibility, o.delivery_mode,
    row_number() OVER (PARTITION BY o.event_id ORDER BY o.starts_at, o.id) AS slot
FROM event_occurrences o JOIN fixture_events e ON e.id = o.event_id;
CREATE INDEX ON fixture_occurrence_details (event_id);

INSERT INTO event_sessions (id, event_id, event_occurrence_id, title, starts_at, ends_at, timezone, status, visibility, delivery_mode, sort_order, created_at, updated_at)
SELECT uuidv7(), o.event_id, o.id, 'Benchmark session ' || part,
    o.starts_at + make_interval(mins => 30 * (part - 1)), o.starts_at + make_interval(mins => 30 * part),
    'Asia/Kuala_Lumpur', o.status,
    CASE WHEN part = 2 AND o.n % 11 = 0 THEN 'private' ELSE o.visibility END,
    o.delivery_mode, part, anchor, anchor
FROM fixture_occurrence_details o CROSS JOIN fixture_settings CROSS JOIN generate_series(1, 2) AS part
WHERE o.n % 5 = 0 AND o.slot = 2;

INSERT INTO event_locations (id, event_id, event_occurrence_id, location_role, venue_id, visibility, status, sort_order, created_at, updated_at)
SELECT uuidv7(), o.event_id, o.id, role.name, v.id,
    CASE WHEN role.name = 'additional' AND o.n % 7 = 0 THEN 'private' ELSE 'public' END,
    'active', role.priority, anchor, anchor
FROM fixture_occurrence_details o CROSS JOIN fixture_settings
CROSS JOIN (VALUES ('primary', 0), ('additional', 1)) AS role(name, priority)
JOIN fixture_venues v ON v.n = 1 + (o.n + o.slot::integer + role.priority) % venue_count
WHERE o.n % 7 = 0 AND o.slot IN (2, 4) AND o.delivery_mode <> 'online';

INSERT INTO event_locations (id, event_id, event_occurrence_id, event_session_id, location_role, venue_id, visibility, status, sort_order, created_at, updated_at)
SELECT uuidv7(), s.event_id, s.event_occurrence_id, s.id, 'primary', v.id, s.visibility, 'active', 0, anchor, anchor
FROM event_sessions s JOIN fixture_occurrence_details o ON o.id = s.event_occurrence_id
CROSS JOIN fixture_settings JOIN fixture_venues v ON v.n = 1 + (o.n + 3) % venue_count
WHERE o.n % 10 = 0 AND s.delivery_mode <> 'online';

INSERT INTO event_involvements (id, event_id, involveable_type, involveable_id, role_code, status, visibility, is_primary, created_at, updated_at)
SELECT uuidv7(), e.id, 'person', p.id, 'speaker', 'active',
    CASE WHEN e.n % 37 = 0 THEN 'private' ELSE 'public' END, true, anchor, anchor
FROM fixture_events e CROSS JOIN fixture_settings
JOIN fixture_persons p ON p.n = 1 + CASE WHEN e.n % 10 < 7 THEN (e.n - 1) % greatest(1, person_count / 20) ELSE (e.n - 1) % person_count END;

INSERT INTO event_references (id, event_id, referenceable_type, referenceable_id, reference_type, visibility, created_at, updated_at)
SELECT uuidv7(), e.id, 'reference', r.id, 'book', 'public', anchor, anchor
FROM fixture_events e CROSS JOIN fixture_settings
JOIN fixture_references r ON r.n = 1 + (e.n - 1) % reference_count
WHERE e.n % 3 = 0;

COMMIT;
ANALYZE;
