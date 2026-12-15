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

$spatialSql = 'select * from events as ev'
    .' inner join lateral (select ev.default_venue_id as venue_id offset 0) as "nearby_effective_venue" on true'
    .' inner join lateral (select min(ST_Distance(location, ST_MakePoint(?, ?))) as distance_km from addressables as nearby_addressables'
    .' where nearby_addressables.addressable_id = coalesce(nearby_effective_venue.venue_id, ev.institution_id) and '
    .'nearby_addressables.addressable_type = case when nearby_effective_venue.venue_id is null then ? else ? end'
    .' and nearby_addressables.is_primary = ? and ST_DWithin(location, ST_MakePoint(?, ?), ?, false)'
    .' having count(*) > 0) as "nearby_owners" on true'
    .' where ev.status = ?';
$spatialBindings = [101.55, 3.15, 'institution', 'venue', true, 101.55, 3.15, 25000, 'approved'];
$effectiveOwner = effectiveOwnerDistanceExperiment($spatialSql, $spatialBindings);

if ($effectiveOwner === null
    || ! str_contains($effectiveOwner[0], 'nearby_addressables.addressable_id = nearby_effective_owner.owner_id')
    || ! str_contains($effectiveOwner[0], 'nearby_addressables.addressable_type = nearby_effective_owner.owner_type')
    || $effectiveOwner[1] !== ['institution', 'venue', 101.55, 3.15, true, 101.55, 3.15, 25000, 'approved']
    || effectiveOwnerDistanceExperiment($spatialSql, []) !== null) {
    throw new RuntimeException('Effective-owner diagnostic must preserve spatial semantics and exact binding order.');
}

echo "Discovery spatial experiment binding reconciliation passed.\n";
