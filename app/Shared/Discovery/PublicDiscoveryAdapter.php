<?php

declare(strict_types=1);

namespace App\Shared\Discovery;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @template TModel of Model
 */
interface PublicDiscoveryAdapter
{
    /** @return list<string> */
    public function publicSearchIds(string $search): array;

    /** @return list<string> */
    public function publicFuzzySearchIds(string $search): array;

    public function normalizedSearch(string $search): ?string;

    /**
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function applyPublicSearch(Builder $query, string $search): Builder;

    /**
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function applyPublicFuzzySearch(Builder $query, string $normalizedSearch): Builder;
}
