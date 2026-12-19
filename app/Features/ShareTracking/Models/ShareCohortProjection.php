<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Models;

use App\Features\ShareTracking\Actions\AssertShareCohortProjectionLifecycleAction;
use App\Features\ShareTracking\Support\CommittedShareSignal;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ShareCohortProjection extends Model
{
    use HasUuids;

    #[\Override]
    protected $table = 'share_cohort_projections';

    public const string STAGE_OBSERVED = CommittedShareSignal::STAGE_OBSERVED;

    public const string STAGE_PARTICIPATED = CommittedShareSignal::STAGE_PARTICIPATED;

    #[\Override]
    protected $fillable = [
        'business_key',
        'outcome',
        'cohort_week',
        'stage',
        'occurred_at',
        'projected_at',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'projected_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (ShareCohortProjection $record): void {
            app(AssertShareCohortProjectionLifecycleAction::class)->updating($record);
        });

        static::deleting(static function (): void {
            app(AssertShareCohortProjectionLifecycleAction::class)->deleting();
        });
    }
}
