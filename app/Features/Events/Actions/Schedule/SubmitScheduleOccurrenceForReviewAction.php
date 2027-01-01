<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Schedule;

use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Features\Catalog\Models\Event as PackageEvent;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Governance\Actions\CreateScopedEventSubmissionAction;
use App\Features\Events\Models\Event;
use App\Models\User;
use BackedEnum;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final readonly class SubmitScheduleOccurrenceForReviewAction
{
    public function __construct(
        private SaveOccurrenceAction $saveOccurrence,
        private CreateScopedEventSubmissionAction $submissions,
    ) {}

    /**
     * @param  array{title: string, starts_at: string, ends_at: string|null, timezone: string, capacity: int|null}  $attributes
     */
    public function handle(string $eventId, User $actor, array $attributes, ?string $note): EventOccurrence
    {
        return DB::transaction(function () use ($eventId, $actor, $attributes, $note): EventOccurrence {
            $event = Event::query()->lockForUpdate()->findOrFail($eventId);

            Gate::forUser($actor)->authorize('update', $event);
            abort_unless((string) $event->status === 'approved' && $actor->canSubmitDirectoryFeedback(), 403);

            $visibility = $event->visibility instanceof BackedEnum ? $event->visibility->value : $event->visibility;
            $occurrence = $this->saveOccurrence->handle($event, [
                ...$attributes,
                'slug' => Str::limit(Str::slug($attributes['title']), 220, '').'-'.Str::lower((string) Str::ulid()),
                'status' => EventOccurrence::DRAFT,
                'visibility' => PackageEvent::PRIVATE,
                'delivery_mode' => (string) ($event->delivery_mode ?: EventFormat::InPerson->value),
                'metadata' => ['public_submission' => ['requested_visibility' => $visibility]],
            ]);

            $this->record($occurrence, $actor, $note);

            return $occurrence;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function proposeChange(
        string $eventId,
        User $actor,
        string $occurrenceId,
        bool $isSession,
        ?string $sessionId,
        array $attributes,
        ?string $note,
    ): void {
        DB::transaction(function () use ($eventId, $actor, $occurrenceId, $isSession, $sessionId, $attributes, $note): void {
            $event = Event::query()->lockForUpdate()->findOrFail($eventId);

            Gate::forUser($actor)->authorize('update', $event);
            abort_unless((string) $event->status === 'approved' && $actor->canSubmitDirectoryFeedback(), 403);

            $occurrence = $event->occurrences()->where('status', EventOccurrence::SCHEDULED)
                ->whereKey($occurrenceId)->lockForUpdate()->firstOrFail();
            $session = $sessionId === null ? null : $occurrence->sessions()->whereKey($sessionId)->lockForUpdate()->firstOrFail();
            $keys = ['title', 'starts_at', 'ends_at', 'timezone', 'capacity'];

            if ($isSession) {
                $keys = [...$keys, 'summary', 'description'];
            }

            $target = $isSession ? $session : $occurrence;

            $this->record($occurrence, $actor, $note, [
                'kind' => $isSession ? 'session' : 'occurrence',
                'session_id' => $sessionId,
                'values' => Arr::only($attributes, $keys),
                'original' => $target === null ? null : Arr::only($target->getRawOriginal(), $keys),
            ]);
        });
    }

    /** @param array<string, mixed>|null $change */
    private function record(EventOccurrence $occurrence, User $actor, ?string $note, ?array $change = null): void
    {
        $data = [
            'submitter_name' => $actor->name,
            'occurrence_title' => $occurrence->title,
            'submission_kind' => 'occurrence',
            'notes' => $note,
        ];

        if ($change !== null) {
            $data['schedule_change'] = $change;
        }

        $this->submissions->handle($occurrence, $actor, $data);
    }
}
