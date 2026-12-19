<?php

declare(strict_types=1);

namespace App\Features\Community\Models;

use App\Features\Community\Actions\AssertCommunityReleaseImmutabilityAction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property array<string, mixed> $cells
 * @property CarbonImmutable|null $published_at
 */
final class CommunityRelease extends Model
{
    use HasUuids;

    #[\Override]
    protected $table = 'community_releases';

    #[\Override]
    protected $fillable = [
        'release_key',
        'period_start',
        'period_end',
        'cells',
        'sharer_count',
        'participant_count',
        'published_by_type',
        'published_by_id',
        'published_by_role',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'cells' => 'array',
            'sharer_count' => 'integer',
            'participant_count' => 'integer',
            'published_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        self::updating(static function (): void {
            app(AssertCommunityReleaseImmutabilityAction::class)->updating();
        });

        self::deleting(static function (): void {
            app(AssertCommunityReleaseImmutabilityAction::class)->deleting();
        });
    }
}
