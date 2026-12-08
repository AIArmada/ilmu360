<?php

declare(strict_types=1);

namespace App\Platform\Search;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class DirectoryRotation
{
    public static function continuationSeed(mixed $seed): string
    {
        if ($seed === null) {
            return now()->format('Y-m-d');
        }

        if (! is_string($seed) || trim($seed) === '' || strlen($seed) > 128) {
            throw ValidationException::withMessages(['directory_seed' => 'The directory seed must be a nonempty string of at most 128 bytes.']);
        }

        return trim($seed);
    }

    public static function pivot(?string $seed = null, ?CarbonInterface $at = null): string
    {
        return md5($seed !== null && $seed !== '' ? $seed : ($at ?? now())->format('Y-m-d'));
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  literal-string  $key
     */
    public static function apply(Builder $query, string $key, ?string $seed = null): void
    {
        $rank = "md5(cast({$key} as text)) collate \"C\"";

        $query->orderByRaw("({$rank} < ?) asc", [self::pivot($seed)])
            ->orderByRaw("{$rank} asc")
            ->orderBy($key);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  literal-string  $key
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @param  'institusi'|'penceramah'  $surface
     * @return LengthAwarePaginator<int, TModel>
     */
    public static function paginate(
        Builder $query,
        string $key,
        ?string $seed,
        int $page,
        int $perPage,
        array $paginationMeta,
        string $surface,
    ): LengthAwarePaginator {
        $started = hrtime(true);
        $page = max(1, $page);
        $offset = ($page - 1) * $perPage;
        $rank = "md5(cast({$key} as text)) collate \"C\"";
        $pivot = self::pivot($seed);
        $tail = (clone $query)->reorder()->whereRaw("{$rank} >= ?", [$pivot]);
        $head = (clone $query)->reorder()->whereRaw("{$rank} < ?", [$pivot]);
        $tailCount = $offset === 0 ? null : (clone $tail)->count();
        $items = $query->getModel()->newCollection();

        if ($tailCount === null || $offset < $tailCount) {
            $items = $tail->orderByRaw("{$rank} asc")->orderBy($key)->offset($offset)->limit($perPage)->get();
        }

        if ($items->count() < $perPage) {
            $tailCount ??= $items->count();
            $headOffset = max(0, $offset - $tailCount);
            $remaining = $perPage - $items->count();
            $wrapped = $head->orderByRaw("{$rank} asc")->orderBy($key)->offset($headOffset)->limit($remaining)->get();
            $items = $items->concat($wrapped);
        }

        $countStarted = hrtime(true);
        $inferredTotal = $items->count() < $perPage && ($page === 1 || $items->isNotEmpty());
        $total = $inferredTotal ? $offset + $items->count() : (clone $query)->reorder()->count();

        DiscoveryPerformance::directoryPage(
            $surface,
            ($countStarted - $started) / 1_000_000,
            (hrtime(true) - $countStarted) / 1_000_000,
            $items->count(),
            $total,
            ! $inferredTotal || $offset > 0,
        );

        return new LengthAwarePaginator($items, $total, $perPage, $page, $paginationMeta);
    }

    public static function sessionSeed(string $key): ?string
    {
        if (! app()->bound('request') || ! request()->hasSession()) {
            return null;
        }

        $session = request()->session();
        $seed = $session->get($key);

        if (is_string($seed) && $seed !== '') {
            return $seed;
        }

        $seed = (string) Str::uuid();
        $session->put($key, $seed);

        return $seed;
    }
}
