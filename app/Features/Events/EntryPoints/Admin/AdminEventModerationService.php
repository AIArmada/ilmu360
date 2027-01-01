<?php

declare(strict_types=1);

namespace App\Features\Events\EntryPoints\Admin;

use App\Features\Events\Api\AdminEventModeration;
use App\Features\Events\Api\EventModeration;
use App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource;
use App\Features\Events\Models\Event;
use App\Models\User;
use App\Platform\Api\Admin\AdminResourceRegistry;
use App\Platform\Api\Admin\Concerns\ProvidesWorkflowResponse;
use App\Shared\Auth\AccountActor;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final readonly class AdminEventModerationService implements AdminEventModeration
{
    use ProvidesWorkflowResponse;

    public function __construct(
        private AdminResourceRegistry $registry,
        private EventModeration $eventModeration,
    ) {}

    public function canModerate(?AccountActor $actor = null): bool
    {
        return $actor instanceof AccountActor && $actor->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']);
    }

    /**
     * @return array{data: array{resource: array<string, mixed>, record: array<string, mixed>, schema: array<string, mixed>}}
     */
    public function schema(string $recordKey, ?AccountActor $actor = null): array
    {
        abort_unless($this->canModerate($actor), 403);
        abort_unless($actor instanceof AccountActor, 403);

        $event = $this->resolveEvent($recordKey);
        $availableActions = $this->filterAvailableActions(
            $actor,
            $event,
            $this->eventModeration->availableActions((string) $event->getKey()),
        );
        $defaultAction = array_key_first($availableActions);

        return [
            'data' => [
                'resource' => $this->registry->metadata(EventResource::class),
                'record' => $this->registry->serializeRecordDetail(EventResource::class, $event),
                'schema' => [
                    'action' => 'moderate_event',
                    'method' => 'POST',
                    'endpoint' => route('api.admin.events.moderate', ['recordKey' => $event->getRouteKey()], false),
                    'defaults' => [
                        'action' => $defaultAction,
                        'reason_code' => null,
                        'note' => null,
                    ],
                    'available_actions' => array_map(
                        static fn (string $key, array $definition): array => ['key' => $key] + $definition,
                        array_keys($availableActions),
                        array_values($availableActions),
                    ),
                    'fields' => [
                        [
                            'name' => 'action',
                            'type' => 'string',
                            'required' => true,
                            'default' => $defaultAction,
                            'allowed_values' => array_keys($availableActions),
                        ],
                        [
                            'name' => 'reason_code',
                            'type' => 'string',
                            'required' => false,
                            'allowed_values' => array_keys($this->eventModeration->reasonOptions()),
                        ],
                        [
                            'name' => 'note',
                            'type' => 'string',
                            'required' => false,
                            'max_length' => 2000,
                        ],
                    ],
                    'conditional_rules' => [
                        [
                            'field' => 'reason_code',
                            'required_when' => ['action' => ['request_changes', 'reject']],
                        ],
                        [
                            'field' => 'note',
                            'required_when' => ['action' => ['request_changes', 'reject']],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{data: array{resource: array<string, mixed>, record: array<string, mixed>}}
     */
    public function moderate(string $recordKey, array $payload, ?AccountActor $actor = null): array
    {
        abort_unless($this->canModerate($actor), 403);
        abort_unless($actor instanceof AccountActor, 403);

        $event = $this->resolveEvent($recordKey);
        $availableActions = $this->eventModeration->availableActions((string) $event->getKey());

        $validated = Validator::make($payload, [
            'action' => ['required', 'string', Rule::in(array_keys($availableActions))],
            'reason_code' => [
                'nullable',
                'string',
                Rule::in(array_keys($this->eventModeration->reasonOptions())),
                Rule::requiredIf(static fn (): bool => in_array(($payload['action'] ?? null), ['request_changes', 'reject'], true)),
            ],
            'note' => [
                Rule::requiredIf(static fn (): bool => in_array(($payload['action'] ?? null), ['request_changes', 'reject'], true)),
                'nullable',
                'string',
                'max:2000',
            ],
        ])->validate();

        $action = (string) $validated['action'];
        $this->authorizeAction($actor, $event, $action);

        $eventId = (string) $event->getKey();
        $actorId = $actor->actorId();
        $note = filled($validated['note'] ?? null) ? (string) $validated['note'] : null;
        $reasonCode = filled($validated['reason_code'] ?? null) ? (string) $validated['reason_code'] : null;

        match ($action) {
            'submit_for_moderation' => $this->eventModeration->submitForModeration($eventId),
            'approve' => $this->eventModeration->approve($eventId, $actorId, $note),
            'request_changes' => $this->eventModeration->requestChanges($eventId, $actorId, (string) $reasonCode, (string) $note),
            'reject' => $this->eventModeration->reject($eventId, $actorId, (string) $reasonCode, (string) $note),
            'cancel' => $this->eventModeration->cancel($eventId, $actorId, $note),
            'reconsider' => $this->eventModeration->reconsider($eventId, $actorId, $note),
            'remoderate' => $this->eventModeration->remoderate($eventId, $actorId, $note),
            'revert_to_draft' => $this->eventModeration->revertToDraft($eventId, $actorId, $note),
            default => throw new \InvalidArgumentException('Unsupported event moderation action.'),
        };

        $event = $event->fresh() ?? $event;

        return $this->workflowResponse(EventResource::class, $event);
    }

    private function resolveEvent(string $recordKey): Event
    {
        /** @var Event $event */
        $event = $this->registry->resolveRecord(EventResource::class, $recordKey);

        return $event;
    }

    /**
     * @param  array<string, array<string, mixed>>  $actions
     * @return array<string, array<string, mixed>>
     */
    private function filterAvailableActions(AccountActor $actor, Event $event, array $actions): array
    {
        if ($actor instanceof User && Gate::forUser($actor)->allows('approve', $event)) {
            return $actions;
        }

        return array_diff_key($actions, array_flip(['approve', 'request_changes', 'reject']));
    }

    private function authorizeAction(AccountActor $actor, Event $event, string $action): void
    {
        if (! in_array($action, ['approve', 'request_changes', 'reject'], true)) {
            return;
        }

        abort_unless($actor instanceof User, 403);
        Gate::forUser($actor)->authorize('approve', $event);
    }
}
