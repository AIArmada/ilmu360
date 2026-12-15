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

echo "Discovery query attempt reconciliation passed.\n";

$venue = 'coalesce(nearby_occurrence_location.venue_id, ev.default_venue_id, nearby_event_location.venue_id)';
$spatialSql = 'select * from events as ev where ev.id = ?'
    .' inner join lateral (select ('.$venue.') as venue_id offset 0) as "nearby_effective_venue" on true'
    .' inner join lateral (select min(ST_Distance(location, ST_MakePoint(?, ?))) as distance_km from addressables as nearby_addressables'
    .' where nearby_addressables.addressable_id = coalesce(nearby_effective_venue.venue_id, ev.institution_id) and '
    .'nearby_addressables.addressable_type = case when nearby_effective_venue.venue_id is null then ? else ? end'
    .' and nearby_addressables.is_primary = ? and ST_DWithin(location, ST_MakePoint(?, ?), ?, false)'
    .' having count(*) > 0) as "nearby_owners" on true'
    .' where ("nearby_effective_venue"."venue_id" is null or exists (select 1 from venues where venues.id = '.$venue.')) and ev.status = ?';
$spatialBindings = ['event', 101.55, 3.15, 'institution', 'venue', true, 101.55, 3.15, 25000, 'approved'];
$grouped = groupedOccurrenceDistanceExperiment($spatialSql, $spatialBindings);

if ($grouped === null
    || str_contains($grouped[0], 'join lateral')
    || ! str_contains($grouped[0], 'group by nearby_addressables.addressable_id, nearby_addressables.addressable_type')
    || $grouped[1] !== ['event', 101.55, 3.15, 'institution', 'venue', true, 101.55, 3.15, 25000, 'institution', 'venue', 'approved']
    || groupedOccurrenceDistanceExperiment($spatialSql, []) !== null) {
    throw new RuntimeException('Grouped spatial diagnostic must preserve owner precedence, placeholder count and binding order.');
}

echo "Discovery spatial experiment binding reconciliation passed.\n";
