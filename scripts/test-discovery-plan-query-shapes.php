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

echo "Discovery query attempt reconciliation passed.\n";
