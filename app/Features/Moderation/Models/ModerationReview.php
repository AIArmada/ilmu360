<?php

namespace App\Features\Moderation\Models;

use AIArmada\Moderation\Models\ModerationAction;
use App\Features\Events\Models\Event;
use App\Platform\Auditing\AuditsModelChanges;
use Database\Factories\ModerationReviewFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * App wrapper around package moderation actions used by moderation transitions
 * and account-deletion cleanup.
 */
class ModerationReview extends ModerationAction implements Auditable
{
    use AuditsModelChanges;

    #[\Override]
    protected $table = 'moderation_actions';

    /**
     * @return BelongsTo<\App\Features\Events\Models\Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'actionable_id');
    }

    protected static function newFactory(): ModerationReviewFactory
    {
        return ModerationReviewFactory::new();
    }
}
