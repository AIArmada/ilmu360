<?php

declare(strict_types=1);

function isDiscoveryDomainSelect(string $sql): bool
{
    return preg_match('/^\s*(select|with)\b/i', $sql) === 1
        && preg_match('/\b(events|event_occurrences|event_sessions|institutions|persons|references|venues|addresses|event_references|event_involvements)\b/i', $sql) === 1;
}

function isDiscoveryScheduleSelection(string $sql): bool
{
    return isDiscoveryDomainSelect($sql)
        && str_contains(strtolower($sql), 'as matching_total')
        && preg_match('/\bfrom\s+"?event_occurrences"?\s+as\s+"?occ"?\b/i', $sql) === 1;
}

function discoveryScheduleAggregateExperimentSql(string $sql): ?string
{
    $baseProjection = 'select "occ"."event_id", "occ"."id" as "occurrence_id"';
    $distanceProjection = ', "nearby_owners"."distance_km"';
    $windowProjection = ', count(*) over () as matching_total, min(floor(extract(epoch from coalesce(occ.ends_at, occ.starts_at)))::bigint) over () as valid_until';
    $nearby = str_starts_with($sql, $baseProjection.$distanceProjection.$windowProjection);
    $projection = $baseProjection.($nearby ? $distanceProjection : '');
    $prefix = $projection.$windowProjection;
    $orderStart = strrpos($sql, ' order by ');

    if (! str_starts_with($sql, $prefix.' from "event_occurrences" as "occ"')
        || $orderStart === false || $orderStart <= strlen($prefix)) {
        return null;
    }

    $title = "trim(coalesce(nullif(trim(coalesce(occ.title, '')), ''), ev.title))";
    $expectedOrder = ' order by '.($nearby ? '"distance_km" asc, ' : '').'"occ"."starts_at" asc, '.$title.' asc, "occ"."id" asc';

    if (preg_match('/\A'.preg_quote($expectedOrder, '/').' limit ([1-9][0-9]*) offset (0|[1-9][0-9]*)\z/D', substr($sql, $orderStart), $matches) !== 1) {
        return null;
    }

    $source = substr($sql, strlen($prefix), $orderStart - strlen($prefix));
    $order = ($nearby ? 'distance_km asc, ' : '').'sort_start asc, sort_title asc, occurrence_id asc';

    return 'with matching as materialized ('.$projection.', "occ"."starts_at" as sort_start, '.$title.' as sort_title, coalesce(occ.ends_at, occ.starts_at) as end_at'.$source
        .'), selected_page as (select * from matching order by '.$order.' limit '.$matches[1].' offset '.$matches[2].')'
        .', totals as (select count(*) as matching_total, min(floor(extract(epoch from end_at))::bigint) as valid_until from matching)'
        .' select selected_page.event_id, selected_page.occurrence_id'.($nearby ? ', selected_page.distance_km' : '').', totals.matching_total, totals.valid_until'
        .' from selected_page cross join totals order by '.$order;
}

function summarizeDiscoveryQueryShapes(array $queries, array $attempted): array
{
    $shapes = [];

    foreach ($queries as $query) {
        $sql = $query['query'];
        $shapes[$sql] ??= ['sql' => $sql, 'calls' => 0, 'total_ms' => 0.0, 'max_bindings' => 0];
        $shapes[$sql]['calls']++;
        $shapes[$sql]['total_ms'] += (float) $query['time'];
        $shapes[$sql]['max_bindings'] = max($shapes[$sql]['max_bindings'], count($query['bindings']));
    }

    $uncompleted = [];

    foreach ($attempted as $sql => $attempt) {
        $completed = $shapes[$sql]['calls'] ?? 0;

        if ($completed < $attempt['calls']) {
            $uncompleted[$sql] = $completed;
        }
    }

    $ranked = array_values($shapes);
    usort($ranked, static fn (array $a, array $b): int => $b['calls'] <=> $a['calls'] ?: $b['total_ms'] <=> $a['total_ms']);

    return ['shapes' => $ranked, 'uncompleted' => $uncompleted];
}
