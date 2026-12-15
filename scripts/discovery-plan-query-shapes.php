<?php

declare(strict_types=1);

function isDiscoveryDomainSelect(string $sql): bool
{
    return preg_match('/^\s*(select|with)\b/i', $sql) === 1
        && preg_match('/\b(events|event_occurrences|event_sessions|institutions|persons|references|venues|addresses|event_references|event_involvements)\b/i', $sql) === 1;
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

function effectiveOwnerDistanceExperiment(string $sql, array $bindings): ?array
{
    $ownerJoin = ' inner join lateral (select min(ST_Distance(';
    $idPredicate = 'nearby_addressables.addressable_id = coalesce(nearby_effective_venue.venue_id, ev.institution_id)';
    $typePredicate = 'nearby_addressables.addressable_type = case when nearby_effective_venue.venue_id is null then ? else ? end';
    $start = strpos($sql, $ownerJoin);
    $type = strpos($sql, $typePredicate);

    if ($start === false || $type === false || $type <= $start
        || substr_count($sql, $ownerJoin) !== 1 || substr_count($sql, $idPredicate) !== 1
        || substr_count($sql, $typePredicate) !== 1 || substr_count($sql, '?') !== count($bindings)) {
        return null;
    }

    $owner = ' inner join lateral (select coalesce(nearby_effective_venue.venue_id, ev.institution_id) as owner_id, '
        .'case when nearby_effective_venue.venue_id is null then ? else ? end as owner_type offset 0) as nearby_effective_owner on true';
    $variant = substr($sql, 0, $start).$owner.substr($sql, $start);
    $variant = str_replace($idPredicate, 'nearby_addressables.addressable_id = nearby_effective_owner.owner_id', $variant);
    $variant = str_replace($typePredicate, 'nearby_addressables.addressable_type = nearby_effective_owner.owner_type', $variant);

    $typeOffset = substr_count(substr($sql, 0, $type), '?');
    $joinOffset = substr_count(substr($sql, 0, $start), '?');
    $ownerTypes = array_splice($bindings, $typeOffset, 2);
    array_splice($bindings, $joinOffset, 0, $ownerTypes);

    if (substr_count($variant, '?') !== count($bindings)) {
        return null;
    }

    return [$variant, $bindings];
}
