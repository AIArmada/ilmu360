<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Authoring;

use AIArmada\Events\Features\Catalog\Actions\SyncEventScopeContentAction;
use AIArmada\Events\Features\Catalog\Models\Event;
use App\Features\Events\Api\EventProjections;
use App\Features\Events\Support\EventModel;
use RuntimeException;

final readonly class SyncEventProjectionsAction implements EventProjections
{
    private const array LINK_TYPE_MAP = [
        'live_url' => 'streaming',
        'event_url' => 'external',
        'recording_url' => 'recording',
    ];

    public function __construct(private SyncEventScopeContentAction $content) {}

    /**
     * @param  array<string, string|null>  $writes
     */
    public function syncLinks(string $eventId, array $writes): void
    {
        $links = [];

        foreach ($writes as $field => $value) {
            $type = self::LINK_TYPE_MAP[$field] ?? null;

            if ($type !== null) {
                $links[$type] = $value === '' ? null : $value;
            }
        }

        if ($links !== []) {
            $this->content->handle($this->resolveEvent($eventId), links: $links);
        }
    }

    /**
     * @param  array<string, mixed>  $audienceWrites
     * @param  array<string, mixed>  $profileWrites
     */
    public function syncAudiences(string $eventId, array $audienceWrites, array $profileWrites): void
    {
        $audiences = [];

        foreach ($audienceWrites as $type => $value) {
            match ($type) {
                'gender' => $audiences['gender'] = in_array($value, [null, '', false], true) ? [] : [(string) $value],
                'age_group' => $audiences['age_group'] = in_array($value, [null, [], ''], true) ? [] : array_values(array_unique(array_map(strval(...), (array) $value))),
                'is_muslim_only' => $audiences['religion'] = $value ? ['muslim_only'] : [],
                default => null,
            };
        }

        if ($audiences !== [] || $profileWrites !== []) {
            $this->content->handle(
                $this->resolveEvent($eventId),
                audiences: $audiences,
                writeChildFriendly: $profileWrites !== [],
                childFriendly: isset($profileWrites['children_allowed']) ? (bool) $profileWrites['children_allowed'] : null,
            );
        }
    }

    private function resolveEvent(string $eventId): Event
    {
        $event = EventModel::query('event')
            ->withoutGlobalScope(\App\Features\Events\Support\UrusEventVisibility::EVENT_SCOPE)
            ->findOrFail($eventId);

        if (! $event instanceof Event) {
            throw new RuntimeException('The configured event must extend Event.');
        }

        return $event;
    }
}
