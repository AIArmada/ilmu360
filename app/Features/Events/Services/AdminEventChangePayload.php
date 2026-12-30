<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use App\Features\Events\Models\Event;
use App\Features\Events\Support\AdminEventInputPreparer;
use App\Features\Events\Support\AdminEventScheduleResolver;

final readonly class AdminEventChangePayload
{
    public function __construct(
        private AdminEventInputPreparer $inputPreparer,
        private AdminEventScheduleResolver $scheduleResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function build(Event $event, array $data): array
    {
        $input = $this->inputPreparer->prepare($data, $event, false);
        $preparedSchedule = $this->scheduleResolver->resolve($data, $input, $event, false);
        $state = $input['state'];
        $schedule = $preparedSchedule['schedule'];

        return [
            'title' => $state['title'] ?? $event->title,
            'description' => array_key_exists('description', $state) ? $state['description'] : $event->description,
            'timezone' => $schedule['timezone'] ?? $event->timezone,
            'starts_at' => $schedule['starts_at'] ?? $event->starts_at?->toIso8601String(),
            'ends_at' => array_key_exists('ends_at', $schedule) ? $schedule['ends_at'] : $event->ends_at?->toIso8601String(),
            'prayer_reference' => $schedule['prayer_reference'] ?? $event->prayer_reference,
            'prayer_offset' => $schedule['prayer_offset'] ?? $event->prayer_offset,
            'prayer_display_text' => $schedule['prayer_display_text'] ?? $event->prayer_display_text,
            'institution_id' => $input['institution_id'],
            'venue_id' => $input['venue_id'],
            'space_ids' => $input['space_ids'],
            'primary_organizer_id' => $input['organizer_id'],
            'primary_organizer_kind' => $input['primary_organizer_kind'],
            'persons' => is_array($state['persons'] ?? null)
                ? array_values(array_filter($state['persons'], is_string(...)))
                : [],
            'other_key_people' => is_array($state['other_key_people'] ?? null) ? $state['other_key_people'] : [],
            'event_format' => $state['event_format'] ?? $event->delivery_mode,
            'gender' => $state['gender'] ?? $event->gender,
            'age_group' => $state['age_group'] ?? $event->age_group,
            'children_allowed' => array_key_exists('children_allowed', $state)
                ? (bool) $state['children_allowed']
                : (bool) ($event->children_allowed ?? false),
            'is_muslim_only' => array_key_exists('is_muslim_only', $state)
                ? (bool) $state['is_muslim_only']
                : (bool) ($event->is_muslim_only ?? false),
            'visibility' => $state['visibility'] ?? $event->visibility,
            'event_url' => array_key_exists('event_url', $state) ? $state['event_url'] : $event->event_url,
            'live_url' => array_key_exists('live_url', $state) ? $state['live_url'] : $event->live_url,
            'recording_url' => array_key_exists('recording_url', $state) ? $state['recording_url'] : $event->recording_url,
            'event_category_ids' => is_array($state['event_category_ids'] ?? null) ? $state['event_category_ids'] : [],
            ...array_intersect_key($state, ['domain_tags' => true]),
            'languages' => is_array($state['languages'] ?? null) ? $state['languages'] : [],
            'references' => is_array($state['references'] ?? null) ? $state['references'] : [],
            'registration_required' => array_key_exists('registration_required', $state)
                ? filter_var($state['registration_required'], FILTER_VALIDATE_BOOL)
                : (bool) $event->accessPolicy?->registration_required,
            'registration_mode' => $state['registration_mode'] ?? $event->resolvedRegistrationMode()->value,
            'pricing_mode' => array_key_exists('pricing_mode', $state) ? $state['pricing_mode'] : $event->getAttribute('pricing_mode'),
        ];
    }
}
