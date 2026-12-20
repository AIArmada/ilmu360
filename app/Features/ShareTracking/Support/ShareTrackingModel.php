<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Support;

use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class ShareTrackingModel
{
    /**
     * @return class-string<Model>
     */
    public static function browserSelection(): string
    {
        return MorphModelResolver::resolve('share_browser_selection');
    }

    /**
     * @return class-string<Model>
     */
    public static function sourceReceipt(): string
    {
        return MorphModelResolver::resolve('share_source_attribution_receipt');
    }

    /**
     * @return class-string<Model>
     */
    public static function effectReceipt(): string
    {
        return MorphModelResolver::resolve('share_effect_receipt');
    }

    /**
     * @return class-string<Model>
     */
    public static function outcomeCorrection(): string
    {
        return MorphModelResolver::resolve('share_outcome_correction');
    }

    /**
     * @return class-string<Model>
     */
    public static function cohortProjection(): string
    {
        return MorphModelResolver::resolve('share_cohort_projection');
    }

    /**
     * @return class-string<Model>
     */
    public static function signalReaderCursor(): string
    {
        return MorphModelResolver::resolve('share_signal_reader_cursor');
    }

    /**
     * @return class-string<Model>
     */
    public static function signalReaderSkip(): string
    {
        return MorphModelResolver::resolve('share_signal_reader_skip');
    }

    /**
     * @return Builder<Model>
     */
    public static function query(string $alias): Builder
    {
        return MorphModelResolver::resolve($alias)::query();
    }
}
