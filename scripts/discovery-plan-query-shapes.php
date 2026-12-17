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
