<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Changes;

use AIArmada\Events\Contracts\EventCloneService;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Models\Organization;
use App\Features\Events\Actions\Schedule\SaveSessionAction;
use App\Features\Events\Api\EventAuthoring;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventReplacementDraft;
use App\Features\Events\Support\UrusEventVisibility;
use App\Features\Membership\Api\MembershipCommands;
use App\Features\Membership\Api\MembershipDirectory;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Organizations\Api\OrganizationAccess;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use JsonException;

final readonly class CreateReplacementDraftAction
{
    public function __construct(
        private EventCloneService $cloneService,
        private EventAuthoring $authoring,
        private SaveSessionAction $saveSession,
        private OrganizationAccess $organizationAccess,
    ) {}

    /**
     * @param  array<string, mixed>  $proposedChanges
     */
    public function handle(Event $source, User $actor, array $proposedChanges = [], ?string $idempotencyKey = null): Event
    {
        if (UrusEventVisibility::isDirectEventWorkspace()) {
            throw ValidationException::withMessages([
                'replacement' => __('Replacement workflows are unavailable in direct event workspaces.'),
            ]);
        }

        $idempotencyKey = $this->resolveIdempotencyKey($source, $actor, $proposedChanges, $idempotencyKey);

        return DB::transaction(function () use ($source, $actor, $proposedChanges, $idempotencyKey): Event {
            $source = Event::query()->withoutOwnerScope()->whereKey($source->getKey())->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('createReplacement', $source);

            if ($source->owner_type === (new Organization)->getMorphClass() && filled($source->owner_id)) {
                $this->organizationAccess->authorizeCreateEvent((string) $actor->getKey(), (string) $source->owner_id);
            }

            $existing = EventReplacementDraft::query()
                ->where('source_event_id', (string) $source->getKey())
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing instanceof EventReplacementDraft) {
                $existingDraft = Event::query()->withoutOwnerScope()->find($existing->draft_event_id);

                if (! $existingDraft instanceof Event) {
                    throw ValidationException::withMessages([
                        'replacement' => __('The replacement draft previously created for this request no longer exists.'),
                    ]);
                }

                return $existingDraft;
            }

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
            $this->copyEventMemberships((string) $source->getKey(), $cloneId);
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

            EventReplacementDraft::query()->create([
                'source_event_id' => (string) $source->getKey(),
                'draft_event_id' => $cloneId,
                'requested_by_id' => (string) $actor->getKey(),
                'idempotency_key' => $idempotencyKey,
            ]);

            return $clone->refresh();
        });
    }

    private function copyEventMemberships(string $sourceEventId, string $cloneEventId): void
    {
        $members = app(MembershipDirectory::class)->members(MemberSubjectType::Event, $sourceEventId);
        $commands = app(MembershipCommands::class);

        foreach ($members as $member) {
            $memberRole = MemberRole::fromSpatieRoleName($member->role);
            $role = $memberRole instanceof MemberRole ? $memberRole->value : $member->role;

            if ($memberRole === MemberRole::Owner || $role === MemberRole::Owner->value) {
                $commands->assignOwner(MemberSubjectType::Event, $cloneEventId, $member->accountId);

                continue;
            }

            $commands->addMember(
                MemberSubjectType::Event,
                $cloneEventId,
                $member->accountId,
                $role,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $proposedChanges
     */
    private function resolveIdempotencyKey(Event $source, User $actor, array $proposedChanges, ?string $idempotencyKey): string
    {
        if (is_string($idempotencyKey)) {
            $idempotencyKey = mb_trim($idempotencyKey);

            if ($idempotencyKey === '' || mb_strlen($idempotencyKey) > 191) {
                throw ValidationException::withMessages([
                    'idempotency_key' => __('The replacement idempotency key must be between 1 and 191 characters.'),
                ]);
            }

            return $idempotencyKey;
        }

        try {
            $encoded = json_encode([
                'source_event_id' => (string) $source->getKey(),
                'actor_id' => (string) $actor->getKey(),
                'proposed_changes' => $this->canonicalize($proposedChanges),
            ], JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages([
                'replacement' => __('The replacement request payload could not be canonicalized.'),
            ]);
        }

        return hash('sha256', $encoded);
    }

    private function canonicalize(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map($this->canonicalize(...), $value);
        }

        ksort($value);

        return array_map($this->canonicalize(...), $value);
    }
}
