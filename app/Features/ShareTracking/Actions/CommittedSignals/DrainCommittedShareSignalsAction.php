<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\CommittedSignals;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use App\Features\ShareTracking\Api\CommittedShareSignals;
use App\Features\ShareTracking\Integrations\Signals\ResolveCommittedShareProperty;
use App\Features\ShareTracking\Support\CommittedShareSignal;
use App\Features\ShareTracking\Support\ShareTrackingModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final readonly class DrainCommittedShareSignalsAction implements CommittedShareSignals
{
    public function __construct(private ResolveCommittedShareProperty $property) {}

    /**
     * @return array{processed: int, projected: int, failed: int}
     */
    public function drain(int $batch = 25): array
    {
        $batch = clamp($batch, 1, 100);
        $propertyId = $this->property->id();
        $processed = 0;
        $projected = 0;
        $failed = 0;

        for ($i = 0; $i < $batch; $i++) {
            $event = $this->nextEvent($propertyId);

            if (! $event instanceof SignalEvent) {
                break;
            }

            $processed++;

            try {
                if ($this->apply($event)) {
                    $projected++;
                }
            } catch (Throwable $throwable) {
                report($throwable);
                $this->skipPast($event);
                $failed++;
            }
        }

        return ['processed' => $processed, 'projected' => $projected, 'failed' => $failed];
    }

    public function resetCursor(): void
    {
        $this->fenced(function (Model $cursor): void {
            $attributes = [
                'last_occurred_at' => null,
                'last_signal_event_id' => null,
                'processed_total' => 0,
            ];

            $cursor->forceFill($attributes);
            ShareTrackingModel::query('share_signal_reader_cursor')
                ->whereKey($cursor->getKey())
                ->update($attributes);

            ShareTrackingModel::query('share_signal_reader_skip')
                ->where('reader_name', CommittedShareSignal::READER_NAME)
                ->delete();
        });
    }

    private function nextEvent(string $propertyId): ?SignalEvent
    {
        return $this->fenced(function (Model $cursor) use ($propertyId): ?SignalEvent {
            $backlog = $this->nextBacklogEvent($cursor, $propertyId);

            if ($backlog instanceof SignalEvent) {
                return $backlog;
            }

            return $this->nextForwardEvent($cursor, $propertyId);
        });
    }

    /** @return Builder<SignalEvent> */
    private function committedEvents(string $propertyId): Builder
    {
        return SignalEvent::query()->globalOnly()
            ->where('tracked_property_id', $propertyId)
            ->where('event_name', CommittedShareSignal::EVENT_NAME)
            ->where('ingestion_source', SignalEvent::INGESTION_SOURCE_TRUSTED);
    }

    private function nextForwardEvent(Model $cursor, string $propertyId): ?SignalEvent
    {
        $query = $this->committedEvents($propertyId);

        $at = $cursor->getAttribute('last_occurred_at');
        $id = $cursor->getAttribute('last_signal_event_id');

        if ($at !== null && $id !== null) {
            $query->where(function ($position) use ($at, $id): void {
                $position->where('occurred_at', '>', $at)
                    ->orWhere(function ($tie) use ($at, $id): void {
                        $tie->where('occurred_at', '=', $at)
                            ->where('id', '>', $id);
                    });
            });
        }

        return $query->orderBy('occurred_at')->orderBy('id')->first();
    }

    private function nextBacklogEvent(Model $cursor, string $propertyId): ?SignalEvent
    {
        $at = $cursor->getAttribute('last_occurred_at');
        $id = $cursor->getAttribute('last_signal_event_id');

        if ($at === null || $id === null) {
            return null;
        }

        $projectionModel = ShareTrackingModel::cohortProjection();
        $skipModel = ShareTrackingModel::signalReaderSkip();

        $events = (new SignalEvent)->getTable();
        $projections = (new $projectionModel)->getTable();
        $skips = (new $skipModel)->getTable();
        $grammar = DB::getQueryGrammar();
        $projectionKey = $grammar->wrap($projections.'.business_key');
        $idempotencyKey = $grammar->wrap($events.'.idempotency_key');
        $sourceEventId = $grammar->wrap($events.'.source_event_id');

        return $this->committedEvents($propertyId)
            ->where(function ($position) use ($at, $id): void {
                $position->where('occurred_at', '<', $at)
                    ->orWhere(function ($tie) use ($at, $id): void {
                        $tie->where('occurred_at', '=', $at)
                            ->where('id', '<', $id);
                    });
            })
            ->whereNotExists(function ($exists) use ($projections, $projectionKey, $idempotencyKey, $sourceEventId): void {
                $exists->select(DB::raw('1'))
                    ->from($projections)
                    ->whereRaw("{$projectionKey} = COALESCE({$idempotencyKey}, {$sourceEventId})");
            })
            ->whereNotExists(function ($exists) use ($skips, $events): void {
                $exists->select(DB::raw('1'))
                    ->from($skips)
                    ->where($skips.'.reader_name', CommittedShareSignal::READER_NAME)
                    ->whereColumn($skips.'.signal_event_id', $events.'.id');
            })
            ->orderBy('occurred_at')->orderBy('id')->first();
    }

    private function apply(SignalEvent $event): bool
    {
        return $this->fenced(function (Model $cursor) use ($event): bool {
            if ($this->isAfterCursor($cursor, $event)) {
                $touchpointId = $this->touchpointIdFor($event);

                $source = AffiliateTouchpoint::query()->whereKey($touchpointId)->first();

                if (! $source instanceof AffiliateTouchpoint
                    || (string) $source->touchpoint_type !== CommittedShareSignal::TOUCHPOINT_TYPE
                ) {
                    throw new InvalidArgumentException("Committed-share source [{$touchpointId}] is missing.");
                }

                $this->projectOnce($event, $source);
                $this->advanceCursor($cursor, $event);

                return true;
            }

            if ($this->isSkipped($event)) {
                return false;
            }

            $key = $this->semanticKeyFor($event);

            if ($key !== null && ShareTrackingModel::query('share_cohort_projection')->where('business_key', $key)->exists()) {
                return false;
            }

            $touchpointId = $this->touchpointIdFor($event);

            $source = AffiliateTouchpoint::query()->whereKey($touchpointId)->first();

            if (! $source instanceof AffiliateTouchpoint
                || (string) $source->touchpoint_type !== CommittedShareSignal::TOUCHPOINT_TYPE
            ) {
                throw new InvalidArgumentException("Committed-share source [{$touchpointId}] is missing.");
            }

            $this->projectOnce($event, $source);
            $this->incrementProcessedTotal($cursor);

            return true;
        });
    }

    private function skipPast(SignalEvent $event): void
    {
        $this->fenced(function (Model $cursor) use ($event): void {
            if ($this->isAfterCursor($cursor, $event)) {
                $this->recordSkip($event);
                $this->advanceCursor($cursor, $event);

                return;
            }

            if ($this->recordSkip($event)) {
                $this->incrementProcessedTotal($cursor);
            }
        });
    }

    /**
     * Runs the work fenced on the cursor row. The row is created with
     * insert-or-ignore OUTSIDE the fencing transaction: catching a
     * duplicate-key failure inside the transaction would abort it on
     * PostgreSQL and desynchronize it in the database, so two concurrent
     * drains racing first initialization must never take that path.
     * The loser of the insert race simply locks the winner's row.
     *
     * @param  callable(Model): mixed  $work
     */
    private function fenced(callable $work): mixed
    {
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->ensureCursorRowExists();

            try {
                return DB::transaction(function () use ($work): mixed {
                    $cursor = ShareTrackingModel::query('share_signal_reader_cursor')
                        ->where('reader_name', CommittedShareSignal::READER_NAME)
                        ->lockForUpdate()
                        ->first();

                    if (! $cursor instanceof Model) {
                        throw new CommittedShareCursorRowMissingException;
                    }

                    return $work($cursor);
                });
            } catch (CommittedShareCursorRowMissingException) {
                continue;
            }
        }

        throw new RuntimeException('Committed-share reader cursor vanished repeatedly.');
    }

    private function ensureCursorRowExists(): void
    {
        $now = CarbonImmutable::now('UTC');

        ShareTrackingModel::query('share_signal_reader_cursor')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'reader_name' => CommittedShareSignal::READER_NAME,
            'processed_total' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function isAfterCursor(Model $cursor, SignalEvent $event): bool
    {
        $at = $cursor->getAttribute('last_occurred_at');

        if ($at === null || $cursor->getAttribute('last_signal_event_id') === null) {
            return true;
        }

        $occurred = CarbonImmutable::parse($event->occurred_at)->setTimezone('UTC');
        $cursorAt = CarbonImmutable::parse($at)->setTimezone('UTC');

        if ($occurred->greaterThan($cursorAt)) {
            return true;
        }

        if ($occurred->lessThan($cursorAt)) {
            return false;
        }

        return strcmp((string) $event->getKey(), (string) $cursor->getAttribute('last_signal_event_id')) > 0;
    }

    private function advanceCursor(Model $cursor, SignalEvent $event): void
    {
        if (! $this->isAfterCursor($cursor, $event)) {
            return;
        }

        $attributes = [
            'last_occurred_at' => CarbonImmutable::parse($event->occurred_at)->setTimezone('UTC'),
            'last_signal_event_id' => (string) $event->getKey(),
            'processed_total' => ((int) $cursor->getAttribute('processed_total')) + 1,
        ];

        $cursor->forceFill($attributes);
        ShareTrackingModel::query('share_signal_reader_cursor')
            ->whereKey($cursor->getKey())
            ->update($attributes);
    }

    private function incrementProcessedTotal(Model $cursor): void
    {
        $attributes = [
            'processed_total' => ((int) $cursor->getAttribute('processed_total')) + 1,
        ];

        $cursor->forceFill($attributes);
        ShareTrackingModel::query('share_signal_reader_cursor')
            ->whereKey($cursor->getKey())
            ->update($attributes);
    }

    private function isSkipped(SignalEvent $event): bool
    {
        return ShareTrackingModel::query('share_signal_reader_skip')
            ->where('reader_name', CommittedShareSignal::READER_NAME)
            ->where('signal_event_id', (string) $event->getKey())
            ->exists();
    }

    private function recordSkip(SignalEvent $event): bool
    {
        $now = CarbonImmutable::now('UTC');

        return ShareTrackingModel::query('share_signal_reader_skip')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'reader_name' => CommittedShareSignal::READER_NAME,
            'signal_event_id' => (string) $event->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]) > 0;
    }

    private function semanticKeyFor(SignalEvent $event): ?string
    {
        $key = $event->idempotency_key ?? $event->source_event_id;

        if (! is_string($key) || ! str_starts_with($key, 'committed-share:')) {
            return null;
        }

        $id = substr($key, strlen('committed-share:'));

        if ($id === '' || mb_strlen($id) > 150) {
            return null;
        }

        return $key;
    }

    private function touchpointIdFor(SignalEvent $event): string
    {
        $key = $event->idempotency_key ?? $event->source_event_id;

        if (! is_string($key) || ! str_starts_with($key, 'committed-share:')) {
            throw new InvalidArgumentException('Committed-share signal carries no semantic key.');
        }

        $id = substr($key, strlen('committed-share:'));

        if ($id === '' || mb_strlen($id) > 150) {
            throw new InvalidArgumentException('Committed-share signal key is malformed.');
        }

        return $id;
    }

    private function projectOnce(SignalEvent $event, AffiliateTouchpoint $source): void
    {
        $key = 'committed-share:'.($source->getKey());

        if (ShareTrackingModel::query('share_cohort_projection')->where('business_key', $key)->exists()) {
            return;
        }

        $properties = $event->properties;
        $properties = is_array($properties) ? $properties : [];
        $occurred = CarbonImmutable::parse($event->occurred_at)->setTimezone('UTC');

        $participated = AffiliateConversion::query()
            ->where('affiliate_link_id', (string) $source->affiliate_link_id)
            ->whereIn('status', CommittedShareSignal::VALID_CONVERSION_STATUSES)
            ->exists();

        // Insert-or-ignore, never catch-and-continue: a duplicate-key
        // failure caught inside this transaction would abort it on
        // PostgreSQL. The cursor fence above already serializes readers,
        // so a loser here means an operator replayed the log while a
        // drain ran — the winner's row IS the projection either way.
        ShareTrackingModel::query('share_cohort_projection')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'business_key' => $key,
            'outcome' => 'committed_share',
            'cohort_week' => (string) ($properties['cohort_week'] ?? $occurred->startOfWeek()->toDateString()),
            'stage' => $participated
                ? CommittedShareSignal::STAGE_PARTICIPATED
                : CommittedShareSignal::STAGE_OBSERVED,
            'occurred_at' => $occurred,
            'projected_at' => CarbonImmutable::now('UTC'),
            'created_at' => CarbonImmutable::now('UTC'),
            'updated_at' => CarbonImmutable::now('UTC'),
        ]);
    }
}
