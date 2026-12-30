<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Changes;

use AIArmada\Events\Contracts\EventCloneService;
use App\Features\Events\Actions\Schedule\SaveSessionAction;
use App\Features\Events\Api\EventAuthoring;
use App\Features\Events\Models\Event;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class CreateReplacementDraftAction
{
    public function __construct(
        private EventCloneService $cloneService,
        private EventAuthoring $authoring,
        private SaveSessionAction $saveSession,
    ) {}

    /**
     * @param  array<string, mixed>  $proposedChanges
     */
    public function handle(Event $source, User $actor, array $proposedChanges = []): Event
    {
        return DB::transaction(function () use ($source, $actor, $proposedChanges): Event {
            $source = Event::query()->withoutOwnerScope()->whereKey($source->getKey())->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('createReplacement', $source);

            if ($source->hasFinalizedReplacement()) {
                throw ValidationException::withMessages([
                    'replacement' => __('This event already has a finalized replacement and cannot create another outgoing replacement.'),
                ]);
            }

            $title = array_key_exists('title', $proposedChanges)
                ? trim((string) $proposedChanges['title'])
                : $source->title;
            $contentOptions = [
                'public_only' => true,
                'relations' => ['involvements', 'languages', 'audiences', 'audienceProfiles', 'timeExpressions', 'accessPolicies', 'referenceRecords'],
                'metadata' => null,
            ];
            $options = [
                ...$contentOptions,
                'clone_occurrences' => false,
                'title' => $title !== '' ? $title : $source->title.' (Replacement)',
                'created_by_type' => $actor->getMorphClass(),
                'created_by_id' => (string) $actor->getKey(),
            ];

            if (array_key_exists('summary', $proposedChanges)) {
                $options['summary'] = $proposedChanges['summary'];
            }

            if (array_key_exists('description', $proposedChanges)) {
                $options['description'] = $proposedChanges['description'];
            }

            if (array_key_exists('visibility', $proposedChanges)) {
                $options['visibility'] = $proposedChanges['visibility'];
            }

            $cloneId = $this->cloneService->cloneEvent((string) $source->getKey(), $options);
            $clone = Event::query()->withoutOwnerScope()->lockForUpdate()->findOrFail($cloneId);

            $source->occurrences()
                ->where('starts_at', '>=', now())
                ->where('visibility', 'public')
                ->whereIn('status', ['scheduled', 'published', 'delayed', 'postponed', 'rescheduled'])
                ->orderBy('starts_at')
                ->get()
                ->each(function (object $occurrence) use ($cloneId, $contentOptions): void {
                    $this->cloneService->cloneOccurrence((string) $occurrence->getKey(), [
                        ...$contentOptions,
                        'target_event_id' => $cloneId,
                        'clone_sessions' => true,
                        'title' => (string) $occurrence->getAttribute('title'),
                    ]);
                });

            if (! array_key_exists('institution_id', $proposedChanges) && ! isset($proposedChanges['venue_id'])) {
                $proposedChanges['institution_id'] = $source->institution_id;
            }

            $primary = $clone->primaryOccurrence;
            $originalStart = $primary?->starts_at;
            $this->authoring->applyContributionUpdate($cloneId, $proposedChanges);

            $currentStart = $primary?->refresh()->starts_at;

            if ($originalStart instanceof CarbonImmutable && $currentStart instanceof CarbonImmutable) {
                $offset = $currentStart->getTimestamp() - $originalStart->getTimestamp();
                if ($offset !== 0) {
                    foreach ($primary->sessions()->whereNotNull('starts_at')->get() as $session) {
                        $sessionStart = $session->getAttribute('starts_at');

                        if (! $sessionStart instanceof CarbonImmutable) {
                            continue;
                        }

                        $sessionEnd = $session->getAttribute('ends_at');

                        $this->saveSession->handle($clone, (string) $primary->getKey(), [
                            'starts_at' => $sessionStart->addSeconds($offset),
                            'ends_at' => $sessionEnd instanceof CarbonImmutable ? $sessionEnd->addSeconds($offset) : null,
                        ], (string) $session->getKey());
                    }
                }
            }

            return $clone->refresh();
        });
    }
}
