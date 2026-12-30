<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use AIArmada\Events\Features\Catalog\Models\EventRevision;
use App\Features\Events\Api\Data\EventCommitmentSnapshot;
use App\Features\Events\Models\Event;
use App\Models\User;
use Illuminate\Support\Str;

final readonly class EventExposureProtection
{
    public function baseline(Event $event): ?EventCommitmentSnapshot
    {
        $revision = $this->baselineRevision($event);

        if (! $revision instanceof EventRevision) {
            return null;
        }

        return EventCommitmentSnapshot::fromArray($revision->payload);
    }

    public function isProtected(Event $event): bool
    {
        if ($this->baselineRevision($event) instanceof EventRevision) {
            return true;
        }

        if ($event->getAttribute('published_at') !== null) {
            return true;
        }

        if ($event->isPubliclyReachable()) {
            return true;
        }

        if ($event->changeAnnouncements()->exists()) {
            return true;
        }

        if ($event->savedBy()->exists()) {
            return true;
        }

        if ($event->responses()->where('response_type', 'going')->where('status', 'active')->exists()) {
            return true;
        }

        if ($event->registrations()->exists()) {
            return true;
        }

        return $event->checkins()->exists();
    }

    public function ensureBaseline(Event $event, ?User $actor = null): ?EventCommitmentSnapshot
    {
        $existing = $this->baseline($event);

        if ($existing instanceof EventCommitmentSnapshot) {
            return $existing;
        }

        if (! $this->isProtected($event)) {
            return null;
        }

        $snapshot = app(CaptureEventCommitmentSnapshot::class)->capture($event, null, true);
        $revisionType = $event->getMorphClass();
        $version = ((int) EventRevision::query()
            ->withoutOwnerScope()
            ->where('revisable_type', $revisionType)
            ->where('revisable_id', (string) $event->getKey())
            ->max('version_no')) + 1;
        $now = now();

        EventRevision::query()->create([
            'revisable_type' => $revisionType,
            'revisable_id' => (string) $event->getKey(),
            'event_id' => (string) $event->getKey(),
            'version_no' => $version,
            'revision_type' => 'exposure_baseline',
            'status' => 'published',
            'title' => $event->title,
            'summary' => is_string($event->summary) ? $event->summary : null,
            'payload' => $snapshot->toArray(),
            'submitted_by_type' => $actor instanceof User ? $actor->getMorphClass() : null,
            'submitted_by_id' => $actor instanceof User ? (string) $actor->getKey() : null,
            'submitted_at' => $now,
            'published_at' => $now,
            'metadata' => [
                'observed_at' => $now->toIso8601String(),
                'observed_not_historical' => true,
                'capture_reason' => 'first_protected_mutation_baseline',
            ],
        ]);

        return $snapshot;
    }

    private function baselineRevision(Event $event): ?EventRevision
    {
        if (! Str::isUuid((string) $event->getKey())) {
            return null;
        }

        return EventRevision::query()
            ->withoutOwnerScope()
            ->where('revisable_type', $event->getMorphClass())
            ->where('revisable_id', (string) $event->getKey())
            ->where('revision_type', 'exposure_baseline')
            ->where('status', 'published')
            ->orderBy('version_no')
            ->first();
    }
}
