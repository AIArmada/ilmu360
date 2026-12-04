<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Authoring;

use AIArmada\Events\Features\Catalog\Models\EventInvolvement;
use AIArmada\Events\Features\Catalog\Models\EventRole;
use App\Features\Events\Support\EventModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Owns the primary organizer involvement row behind Event::setPrimaryOrganizer.
 */
final readonly class SyncEventOrganizerAction
{
    public function handle(string $eventId, ?string $organizerType, ?string $organizerId): void
    {
        if (($organizerType === null) !== ($organizerId === null)
            || ($organizerId !== null && ! Str::isUuid($organizerId))) {
            throw ValidationException::withMessages(['organizer' => 'Select a valid organizer.']);
        }

        DB::transaction(function () use ($eventId, $organizerType, $organizerId): void {
            EventModel::query('event')->withoutOwnerScope()->whereKey($eventId)->lockForUpdate()->firstOrFail();
            $this->syncLocked($eventId, $organizerType, $organizerId);
        });
    }

    private function syncLocked(string $eventId, ?string $organizerType, ?string $organizerId): void
    {
        $involvement = EventInvolvement::query()
            ->where('event_id', $eventId)
            ->whereNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->where('role_code', 'organizer')
            ->where('is_primary', true)
            ->first();

        if ($organizerType === null || $organizerId === null) {
            if ($involvement !== null && ! $involvement->delete()) {
                throw new \RuntimeException('Organizer involvement deletion was vetoed.');
            }

            return;
        }

        $attributes = [
            'event_id' => $eventId,
            'event_occurrence_id' => null,
            'event_session_id' => null,
            'involveable_type' => $organizerType,
            'involveable_id' => $organizerId,
            'event_role_id' => EventRole::where('code', 'organizer')->value('id'),
            'role_code' => 'organizer',
            'status' => 'confirmed',
            'visibility' => 'public',
            'prominence' => 0,
            'is_featured' => false,
            'is_primary' => true,
            'sort_order' => 0,
        ];

        if ($involvement instanceof EventInvolvement) {
            $involvement->fill($attributes);

            if ($involvement->isDirty()) {
                if (! $involvement->save()) {
                    throw new \RuntimeException('Organizer involvement save was vetoed.');
                }
            }

            return;
        }

        $involvement = new EventInvolvement($attributes);
        $involvement->{$involvement->getKeyName()} = (string) Str::uuid();
        if (! $involvement->save()) {
            throw new \RuntimeException('Organizer involvement save was vetoed.');
        }
    }
}
