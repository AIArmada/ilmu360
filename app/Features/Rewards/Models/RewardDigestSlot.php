<?php

declare(strict_types=1);

namespace App\Features\Rewards\Models;

use App\Features\Rewards\Actions\AssertRewardDigestSlotLifecycleAction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property array<int, string> $categories
 * @property array<string, mixed> $payload
 * @property CarbonImmutable|null $due_at
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $cancelled_at
 */
class RewardDigestSlot extends Model
{
    use HasUuids;

    public const string STATUS_PLANNED = 'planned';

    public const string STATUS_SENDING = 'sending';

    public const string STATUS_SENT = 'sent';

    public const string STATUS_CANCELLED = 'cancelled';

    #[\Override]
    protected $table = 'reward_digest_slots';

    #[\Override]
    protected $fillable = [
        'recipient_type',
        'recipient_id',
        'local_day',
        'plan_key',
        'status',
        'categories',
        'payload',
        'timezone',
        'due_at',
        'sent_at',
        'cancelled_at',
        'communication_id',
    ];

    protected function casts(): array
    {
        return [
            'categories' => 'array',
            'payload' => 'array',
            'due_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (RewardDigestSlot $record): void {
            app(AssertRewardDigestSlotLifecycleAction::class)->updating($record);
        });

        static::deleting(static function (): void {
            app(AssertRewardDigestSlotLifecycleAction::class)->deleting();
        });
    }
}
