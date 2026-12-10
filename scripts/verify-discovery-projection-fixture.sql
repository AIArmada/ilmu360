\set ON_ERROR_STOP on
WITH expected_occurrences AS MATERIALIZED (
    SELECT o.id AS occurrence_id, o.event_id, coalesce(o.ends_at, o.starts_at) AS effective_end_at
    FROM events e JOIN event_occurrences o ON o.event_id = e.id
    WHERE e.status = 'approved' AND e.visibility = 'public' AND e.published_at IS NOT NULL
      AND o.status IN ('published', 'completed') AND o.visibility = 'public'
), expected_events AS MATERIALIZED (
    SELECT DISTINCT event_id FROM expected_occurrences
), occurrence_diff AS (
    SELECT count(*) FILTER (WHERE p.occurrence_id IS NULL) AS missing,
           count(*) FILTER (WHERE s.occurrence_id IS NULL) AS unexpected,
           count(*) FILTER (WHERE s.occurrence_id IS NOT NULL AND p.occurrence_id IS NOT NULL
             AND (s.event_id IS DISTINCT FROM p.event_id OR s.effective_end_at IS DISTINCT FROM p.effective_end_at)) AS mismatched
    FROM expected_occurrences s FULL JOIN event_occurrence_discovery p USING (occurrence_id)
), event_diff AS (
    SELECT count(*) FILTER (WHERE p.event_id IS NULL) AS missing,
           count(*) FILTER (WHERE s.event_id IS NULL) AS unexpected
    FROM expected_events s FULL JOIN event_discovery_projections p USING (event_id)
)
SELECT json_build_object(
    'expected_events', (SELECT count(*) FROM expected_events),
    'actual_events', (SELECT count(*) FROM event_discovery_projections),
    'expected_occurrences', (SELECT count(*) FROM expected_occurrences),
    'actual_occurrences', (SELECT count(*) FROM event_occurrence_discovery),
    'expected_upcoming', (SELECT count(*) FROM expected_occurrences WHERE effective_end_at >= statement_timestamp()),
    'actual_upcoming', (SELECT count(*) FROM event_occurrence_discovery WHERE effective_end_at >= statement_timestamp()),
    'missing_events', (SELECT missing FROM event_diff),
    'unexpected_events', (SELECT unexpected FROM event_diff),
    'missing_occurrences', (SELECT missing FROM occurrence_diff),
    'unexpected_occurrences', (SELECT unexpected FROM occurrence_diff),
    'mismatched_occurrences', (SELECT mismatched FROM occurrence_diff)
);
