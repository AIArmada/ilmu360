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

function groupedOccurrenceDistanceExperiment(string $sql, array $bindings): ?array
{
    $venue = 'coalesce(nearby_occurrence_location.venue_id, ev.default_venue_id, nearby_event_location.venue_id)';
    $venueJoin = ' inner join lateral (select ('.$venue.') as venue_id offset 0) as "nearby_effective_venue" on true';
    $startToken = $venueJoin.' inner join lateral (';
    $endToken = ' having count(*) > 0) as "nearby_owners" on true';
    $idPredicate = 'nearby_addressables.addressable_id = coalesce(nearby_effective_venue.venue_id, ev.institution_id) and ';
    $typePredicate = 'nearby_addressables.addressable_type = case when nearby_effective_venue.venue_id is null then ? else ? end';
    $start = strpos($sql, $startToken);
    $end = strpos($sql, $endToken);
    $type = strpos($sql, $typePredicate);

    if ($start === false || $end === false || $type === false || $type <= $start || $type >= $end
        || substr_count($sql, $startToken) !== 1 || substr_count($sql, $endToken) !== 1
        || substr_count($sql, '?') !== count($bindings)) {
        return null;
    }

    $ownerQuery = substr($sql, $start + strlen($startToken), $end - $start - strlen($startToken));
    if (! str_starts_with($ownerQuery, 'select min(') || substr_count($ownerQuery, $idPredicate) !== 1
        || substr_count($ownerQuery, $typePredicate) !== 1) {
        return null;
    }

    $ownerQuery = 'select nearby_addressables.addressable_id, nearby_addressables.addressable_type, '.substr($ownerQuery, strlen('select '));
    $ownerQuery = str_replace($idPredicate, '', $ownerQuery);
    $ownerQuery = str_replace($typePredicate, 'nearby_addressables.addressable_type in (?, ?)', $ownerQuery);
    $ownerQuery .= ' group by nearby_addressables.addressable_id, nearby_addressables.addressable_type';

    $suffix = substr($sql, $end + strlen($endToken));
    $suffix = str_replace('"nearby_effective_venue"."venue_id" is null', $venue.' is null', $suffix, $replaced);

    if ($replaced !== 1) {
        return null;
    }

    $variant = substr($sql, 0, $start).' inner join ('.$ownerQuery.') as "nearby_owners" on '
        .'nearby_owners.addressable_id = coalesce('.$venue.', ev.institution_id) and '
        .'nearby_owners.addressable_type = case when '.$venue.' is null then ? else ? end'.$suffix;
    $typeOffset = substr_count(substr($sql, 0, $type), '?');
    $joinOffset = substr_count(substr($sql, 0, $end + strlen($endToken)), '?');
    array_splice($bindings, $joinOffset, 0, array_slice($bindings, $typeOffset, 2));

    if (substr_count($variant, '?') !== count($bindings) || str_contains($variant, 'nearby_effective_venue')) {
        return null;
    }

    return [$variant, $bindings];
}
