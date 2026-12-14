<?php

declare(strict_types=1);

namespace App\Platform\Search;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;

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
        $page = DiscoveryPageBounds::validate($page, $perPage);
        $started = hrtime(true);
        $pivot = self::pivot($seed);
        $rank = "md5(cast({$key} as text)) collate \"C\"";
        $offset = ($page - 1) * $perPage;
        $range = (clone $query)->withoutEagerLoads()->reorder()->orderByRaw("{$rank} asc")->orderBy($key);
        $upper = (clone $range)->whereRaw("{$rank} >= ?", [$pivot]);
        if ($offset === 0) {
            $lower = (clone $range)->whereRaw("{$rank} < ?", [$pivot])->limit($perPage);
            $firstPage = (clone $upper)->limit($perPage)->toBase()->unionAll($lower->toBase());
            $items = $query->getModel()->newModelQuery()
                ->fromSub($firstPage, $query->getModel()->getTable())
                ->orderByRaw("({$rank} < ?) asc", [$pivot])
                ->orderByRaw("{$rank} asc")
                ->orderBy($key)
                ->limit($perPage)
                ->get();
        } else {
            $items = (clone $upper)->offset($offset)->limit($perPage)->get();
        }

        if ($offset > 0 && $items->count() < $perPage) {
            $lowerOffset = $offset > 0 && $items->isEmpty()
                ? max(0, $offset - (clone $upper)->reorder()->count())
                : 0;
            $items = $items->concat((clone $range)
                ->whereRaw("{$rank} < ?", [$pivot])
                ->offset($lowerOffset)
                ->limit($perPage - $items->count())
                ->get());
        }

        $hydrationStarted = hrtime(true);
        $items->load($query->getEagerLoads());
        $eagerHydrationMs = (hrtime(true) - $hydrationStarted) / 1_000_000;

        return DirectoryPageQuery::complete($query, $items, $page, $perPage, $paginationMeta, $surface, $started, $eagerHydrationMs);
    }

    public static function requestedCursor(mixed $cursor, bool $rotated, bool $numberedPage): ?string
    {
        if ($cursor === null) {
            return null;
        }

        if (! $rotated || $numberedPage || ! is_string($cursor) || $cursor === '' || strlen($cursor) > 2048) {
            throw ValidationException::withMessages(['directory_cursor' => 'Use a valid directory cursor without a page number, search or alternate sort.']);
        }

        return $cursor;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  literal-string  $key
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @param  'institusi'|'penceramah'  $surface
     * @return array{paginator: LengthAwarePaginator<int, TModel>, next_cursor: ?string}
     */
    public static function paginateWithContinuation(
        Builder $query,
        string $key,
        string $seed,
        int $page,
        int $perPage,
        array $paginationMeta,
        string $surface,
        ?string $cursor,
        ?string $actorId,
        bool $liveUpcomingClock = false,
    ): array {
        $scopeQuery = (clone $query)->reorder()->select($key)->toBase();
        $bindings = $scopeQuery->getBindings();

        if ($liveUpcomingClock) {
            $bindings = array_map(static fn (mixed $binding): mixed => $binding instanceof CarbonInterface ? 'live-upcoming-clock' : $binding, $bindings);
        }

        $scope = hash('sha256', serialize([
            $surface, $seed, $perPage, $actorId, $scopeQuery->toSql(), $bindings,
        ]));

        if ($cursor === null) {
            $paginator = self::paginate($query, $key, $seed, $page, $perPage, $paginationMeta, $surface);
            $hasMore = $paginator->hasMorePages();
        } else {
            $position = self::decodeCursor($cursor, $scope);
            $page = $position['page'];
            $lastId = $position['id'];
            $pivot = self::pivot($seed);
            $lastRank = md5($lastId);
            $rank = "md5(cast({$key} as text)) collate \"C\"";
            $started = hrtime(true);
            $range = (clone $query)->withoutEagerLoads()->reorder()->orderByRaw("{$rank} asc")->orderBy($key);
            $items = (clone $range)
                ->whereRaw("{$rank} ".($lastRank < $pivot ? '<' : '>=').' ?', [$pivot])
                ->whereRaw("({$rank}, {$key}) > (?, ?::uuid)", [$lastRank, $lastId])
                ->limit($perPage + 1)
                ->get();

            if ($lastRank >= $pivot && $items->count() <= $perPage) {
                $items = $items->concat((clone $range)
                    ->whereRaw("{$rank} < ?", [$pivot])
                    ->limit($perPage + 1 - $items->count())
                    ->get());
            }

            $hasMore = $items->count() > $perPage;
            $items = $items->take($perPage)->values();
            $hydrationStarted = hrtime(true);
            $items->load($query->getEagerLoads());
            $countStarted = hrtime(true);
            $total = (clone $query)->reorder()->count();

            DiscoveryPerformance::directoryPage(
                $surface,
                ($countStarted - $started) / 1_000_000,
                (hrtime(true) - $countStarted) / 1_000_000,
                $items->count(),
                $total,
                true,
                ($countStarted - $hydrationStarted) / 1_000_000,
            );

            $paginator = new LengthAwarePaginator($items, $total, $perPage, $page, $paginationMeta);
        }

        $last = $paginator->getCollection()->last();
        $next = $hasMore && $last instanceof Model
            ? Crypt::encryptString(json_encode(['scope' => $scope, 'id' => (string) $last->getKey(), 'page' => $page + 1], JSON_THROW_ON_ERROR))
            : null;

        return [
            'paginator' => new DirectoryContinuationPaginator($paginator, $seed, $next, $cursor !== null),
            'next_cursor' => $next,
        ];
    }

    /** @return array{id: string, page: int} */
    private static function decodeCursor(string $cursor, string $scope): array
    {
        try {
            $value = json_decode(Crypt::decryptString($cursor), true, 512, JSON_THROW_ON_ERROR);

            if (is_array($value) && ($value['scope'] ?? null) === $scope
                && is_string($value['id'] ?? null) && Str::isUuid($value['id'])
                && is_int($value['page'] ?? null) && $value['page'] >= 2 && $value['page'] < PHP_INT_MAX) {
                return ['id' => $value['id'], 'page' => $value['page']];
            }
        } catch (DecryptException|JsonException) {
        }

        throw ValidationException::withMessages(['directory_cursor' => 'The directory cursor is invalid or no longer matches these filters.']);
    }
}
