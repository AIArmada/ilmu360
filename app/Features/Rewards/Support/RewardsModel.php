<?php

declare(strict_types=1);

namespace App\Features\Rewards\Support;

use App\Features\Rewards\Models\RewardDigestSlot;
use Illuminate\Database\Eloquent\Builder;

final class RewardsModel
{
    public const string SLOT_PLANNED = 'planned';

    public const string SLOT_SENDING = 'sending';

    public const string SLOT_SENT = 'sent';

    public const string SLOT_CANCELLED = 'cancelled';

    /**
     * @return class-string<RewardDigestSlot>
     */
    public static function digestSlot(): string
    {
        return RewardDigestSlot::class;
    }

    /**
     * @return Builder<RewardDigestSlot>
     */
    public static function digestSlotQuery(): Builder
    {
        return self::digestSlot()::query();
    }
}
