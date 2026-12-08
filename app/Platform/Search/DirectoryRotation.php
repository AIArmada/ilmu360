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
        $query = (clone $query)->reorder();
        self::apply($query, $key, $seed);

        return DirectoryPageQuery::paginate($query, $page, $perPage, $paginationMeta, $surface);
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
