<?php

declare(strict_types=1);

namespace App\Features\Discovery\Api\Data;

final readonly class EventSearchPage
{
    /**
     * @param  list<EventListData>  $items
     * @param  array<string, float>  $distances  Event id => rounded distance in kilometres.
     */
    public function __construct(
        public array $items,
        public array $distances,
        public int $total,
        public int $perPage,
        public int $currentPage,
        public int $lastPage,
        public ?int $from,
        public ?int $to,
        public bool $hasMorePages,
    ) {}

    /**
     * @return list<EventListData>
     */
    public function items(): array
    {
        return $this->items;
    }

    public function total(): int
    {
        return $this->total;
    }
}
