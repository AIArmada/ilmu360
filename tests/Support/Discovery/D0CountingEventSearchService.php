<?php

declare(strict_types=1);

namespace Tests\Support\Discovery;

use App\Features\Discovery\Api\Data\EventSearchSelection;
use App\Features\Discovery\Services\EventSearchService;
use App\Features\Events\Models\Event;

final class D0CountingEventSearchService extends EventSearchService
{
    public int $searchCalls = 0;

    public int $nearbyCalls = 0;

    /** @var list<array{query: ?string, filters: array<string, mixed>, perPage: int}> */
    public array $searchArguments = [];

    /** @var list<Event> */
    public array $results = [];

    public function __construct() {}

    public function selectPage(
        ?string $query = null,
        array $filters = [],
        int $perPage = 20,
        string $sort = 'time',
        ?float $lat = null,
        ?float $lng = null,
        ?int $radiusKm = null,
        ?int $page = null,
    ): EventSearchSelection {
        if ($lat !== null && $lng !== null) {
            $this->nearbyCalls++;
        } else {
            $this->searchCalls++;
            $this->searchArguments[] = ['query' => $query, 'filters' => $filters, 'perPage' => $perPage];
        }

        $ids = array_map(static fn (Event $event): string => (string) $event->getKey(), $this->results);
        $total = count($ids);

        return new EventSearchSelection(
            eventIds: $ids,
            distances: [],
            total: $total,
            perPage: $perPage,
            currentPage: 1,
            lastPage: 1,
            from: $total > 0 ? 1 : null,
            to: $total > 0 ? $total : null,
            hasMorePages: false,
        );
    }
}
