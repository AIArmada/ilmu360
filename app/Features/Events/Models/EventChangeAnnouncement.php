<?php

namespace App\Features\Events\Models;

use AIArmada\Events\Features\Changes\Models\EventUpdate;
use App\Features\Events\Actions\Changes\InitializeEventChangeAnnouncementAction;
use App\Features\Events\Api\Enums\EventChangeType;
use App\Features\Events\Api\EventChangeSeverity;
use App\Models\User;
use Database\Factories\EventChangeAnnouncementFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read Event|null $event
 * @property-read EventChangeType $update_type
 * @property-write EventChangeType|string $update_type
 * @property-read EventChangeSeverity $severity
 * @property-write EventChangeSeverity|string $severity
 */
class EventChangeAnnouncement extends EventUpdate
{
    #[\Override]
    protected $table = 'event_updates';

    #[\Override]
    protected $fillable = [
        'id',
        'event_id',
        'replacement_event_id',
        'update_type',
        'title',
        'message',
        'notes',
        'severity',
        'visibility',
        'is_pinned',
        'starts_showing_at',
        'stops_showing_at',
        'published_at',
        'archived_at',
        'created_by_type',
        'created_by_id',
        'metadata',
    ];

    #[\Override]
    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'update_type' => EventChangeType::class,
            'severity' => EventChangeSeverity::class,
        ]);
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function replacementEvent(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'replacement_event_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    #[\Override]
    protected static function newFactory(): EventChangeAnnouncementFactory
    {
        return EventChangeAnnouncementFactory::new();
    }

    #[\Override]
    protected static function boot(): void
    {
        parent::boot();

        static::creating(static function (self $model): void {
            app(InitializeEventChangeAnnouncementAction::class)->handle($model);
        });
    }

    /**
     * @param  Builder<EventChangeAnnouncement>  $query
     */
    #[Scope]
    protected function published(Builder $query): void
    {
        $now = now();

        $query
            ->where('visibility', 'public')
            ->whereNotNull('published_at')
            ->where('published_at', '<=', $now)
            ->whereNull('archived_at')
            ->where(function (Builder $windowQuery) use ($now): void {
                $windowQuery
                    ->whereNull('starts_showing_at')
                    ->orWhere('starts_showing_at', '<=', $now);
            })
            ->where(function (Builder $windowQuery) use ($now): void {
                $windowQuery
                    ->whereNull('stops_showing_at')
                    ->orWhere('stops_showing_at', '>', $now);
            });
    }
}
