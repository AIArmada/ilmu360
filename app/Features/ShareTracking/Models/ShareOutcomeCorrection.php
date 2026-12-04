<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Models;

use Database\Factories\ShareOutcomeCorrectionFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[\Illuminate\Database\Eloquent\Attributes\UseFactory(ShareOutcomeCorrectionFactory::class)]
class ShareOutcomeCorrection extends Model
{
    /** @use HasFactory<ShareOutcomeCorrectionFactory> */
    use HasFactory;

    use HasUuids;

    #[\Override]
    protected $table = 'share_outcome_corrections';

    #[\Override]
    protected $fillable = [
        'conversion_id',
        'business_key',
        'reason',
        'actor_type',
        'actor_id',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
        ];
    }
}
