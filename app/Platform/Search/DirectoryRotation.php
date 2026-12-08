<?php

declare(strict_types=1);

namespace App\Platform\Search;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class DirectoryRotation
{
    public static function pivot(?string $seed = null, ?CarbonInterface $at = null): string
    {
        return md5($seed !== null && $seed !== '' ? $seed : ($at ?? now())->format('Y-m-d'));
    }

    /**
     * @template TModel of Model
     * @param Builder<TModel> $query
     */
    public static function apply(Builder $query, ?string $seed = null): void
    {
        $key = $query->getModel()->getQualifiedKeyName();
        $column = $query->getQuery()->getGrammar()->wrap($key);
        $rank = "md5(cast({$column} as text)) collate \"C\"";

        $query->orderByRaw("({$rank} < ?) asc", [self::pivot($seed)])
            ->orderByRaw("{$rank} asc")
            ->orderBy($key);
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
