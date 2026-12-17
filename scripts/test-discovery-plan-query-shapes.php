<?php

declare(strict_types=1);

require __DIR__.'/discovery-plan-query-shapes.php';

$events = 'select * from events where id = ?';
$persons = 'select * from persons';
$references = 'select * from "references"';
$queries = [
    ['query' => $events, 'time' => 2.0, 'bindings' => ['a']],
    ['query' => $persons, 'time' => 10.0, 'bindings' => []],
    ['query' => $events, 'time' => 3.0, 'bindings' => ['b']],
];
$attempts = [
    $persons => ['calls' => 1, 'bindings' => []],
    $events => ['calls' => 2, 'bindings' => ['b']],
];

$complete = summarizeDiscoveryQueryShapes($queries, $attempts);

if ($complete['uncompleted'] !== []
    || array_column($complete['shapes'], 'sql') !== [$events, $persons]
    || $complete['shapes'][0]['calls'] !== 2
    || $complete['shapes'][0]['total_ms'] !== 5.0
    || $complete['shapes'][0]['max_bindings'] !== 1) {
    throw new RuntimeException('Completed SQL attempts must survive ranking by frequency.');
}

$attempts[$events]['calls']++;
$attempts[$references] = ['calls' => 1, 'bindings' => []];
$interrupted = summarizeDiscoveryQueryShapes($queries, $attempts);

if ($interrupted['uncompleted'] !== [$events => 2, $references => 0]) {
    throw new RuntimeException('Repeated and entirely interrupted SQL attempts must remain visible.');
}

if (! isDiscoveryDomainSelect('select * from events join event_occurrences on true')
    || ! isDiscoveryDomainSelect('select * from "events"')
    || isDiscoveryDomainSelect('select * from cache')
    || isDiscoveryDomainSelect('delete from events')) {
    throw new RuntimeException('Domain plans must include normalized discovery reads, but not cache queries or writes.');
}

if (! isDiscoveryScheduleSelection('select "occ"."event_id", count(*) over () as matching_total from "event_occurrences" as "occ" where "occ"."id" = ?')
    || isDiscoveryScheduleSelection('select * from "event_occurrences" as "occ"')
    || isDiscoveryScheduleSelection('select count(*) over () as matching_total from institutions')
    || isDiscoveryScheduleSelection('delete from "event_occurrences" as "occ"')) {
    throw new RuntimeException('Schedule spill diagnostics must identify actual occurrence selection statements.');
}

$titleOrder = "trim(coalesce(nullif(trim(coalesce(occ.title, '')), ''), ev.title))";
$windowProjection = ', count(*) over () as matching_total, min(floor(extract(epoch from coalesce(occ.ends_at, occ.starts_at)))::bigint) over () as valid_until';
$baseProjection = 'select "occ"."event_id", "occ"."id" as "occurrence_id"';
$source = ' from "event_occurrences" as "occ" inner join (select id, title from events where visibility = ? order by id) as ev on ev.id = occ.event_id where occ.starts_at >= ?';
$order = '"occ"."starts_at" asc, '.$titleOrder.' asc, "occ"."id" asc limit 12 offset 12';

foreach ([false, true] as $nearby) {
    $original = $baseProjection.($nearby ? ', "nearby_owners"."distance_km"' : '').$windowProjection.$source.' order by '.($nearby ? '"distance_km" asc, ' : '').$order;
    $alternative = discoveryScheduleAggregateExperimentSql($original);

    if ($alternative === null
        || ! str_contains($alternative, $source)
        || substr_count($alternative, '?') !== substr_count($original, '?')
        || ! str_contains($alternative, 'limit 12 offset 12')
        || ! str_contains($alternative, 'min(floor(extract(epoch from end_at))::bigint) as valid_until')
        || str_contains($alternative, 'over ()')
        || str_contains($alternative, 'selected_page.distance_km') !== $nearby
        || discoveryScheduleAggregateExperimentSql(str_replace('"occ"."starts_at" asc', '"occ"."starts_at" desc', $original)) !== null
        || discoveryScheduleAggregateExperimentSql(str_replace('order by '.($nearby ? '"distance_km" asc, ' : '').$order, 'order by case when ev.title = ? then 0 else 1 end, '.$order, $original)) !== null) {
        throw new RuntimeException('Experimental aggregate pagination must preserve the exact supported query shape and bindings, and reject unsupported ordering.');
    }
}

echo "Discovery query attempt reconciliation passed.\n";
