<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;
use App\Shared\Auth\UserMorphType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Preserves account communication preferences, destinations and inboxes
 * across deletion and restoration. Scoped family and trigger rules remain
 * untouched when the base preference is detached.
 */
final readonly class ManageCommunicationsAccountLifecycleAction
{
    public function __construct(
        private UserMorphType $userMorphType,
    ) {}

    /** @return array<string, mixed> */
    public function snapshot(string $accountId): array
    {
        return [
            'notification_setting' => $this->basePreference($accountId)?->attributesToArray(),
            'notification_destinations' => CommunicationDestination::query()
                ->where('recipient_type', $this->userMorphClass())
                ->where('recipient_id', $accountId)
                ->get()
                ->map(static fn (CommunicationDestination $destination): array => $destination->attributesToArray())
                ->all(),
            'notification_inboxes' => NotificationInbox::query()
                ->where('recipient_type', $this->userMorphClass())
                ->where('recipient_id', $accountId)
                ->get()
                ->map(static fn (NotificationInbox $inbox): array => $inbox->attributesToArray())
                ->all(),
        ];
    }

    public function detach(string $accountId): void
    {
        $this->basePreferenceQuery($accountId)->delete();

        CommunicationDestination::query()
            ->where('recipient_type', $this->userMorphClass())
            ->where('recipient_id', $accountId)
            ->delete();

        NotificationInbox::query()
            ->where('recipient_type', $this->userMorphClass())
            ->where('recipient_id', $accountId)
            ->delete();
    }

    /** @param array<string, mixed> $snapshot */
    public function restore(string $accountId, array $snapshot): void
    {
        $preference = $snapshot['notification_setting'] ?? null;

        if (is_array($preference) && $this->belongsToAccount($preference, $accountId)
            && ($preference['channel'] ?? null) === null
            && ($preference['category'] ?? null) === null
            && ($preference['scope_type'] ?? null) === null
            && ! $this->basePreferenceQuery($accountId)->exists()) {
            $this->restorePreference($preference);
        }

        $destinations = $snapshot['notification_destinations'] ?? [];
        $inboxes = $snapshot['notification_inboxes'] ?? [];

        foreach (is_array($destinations) ? $destinations : [] as $attributes) {
            if (is_array($attributes) && $this->belongsToAccount($attributes, $accountId)) {
                $this->restoreDestination($attributes);
            }
        }

        foreach (is_array($inboxes) ? $inboxes : [] as $attributes) {
            if (is_array($attributes) && $this->belongsToAccount($attributes, $accountId)) {
                $this->restoreInbox($attributes);
            }
        }
    }

    private function basePreference(string $accountId): ?CommunicationPreference
    {
        return $this->basePreferenceQuery($accountId)->first();
    }

    /**
     * @return Builder<CommunicationPreference>
     */
    private function basePreferenceQuery(string $accountId): Builder
    {
        return CommunicationPreference::query()
            ->where('recipient_type', $this->userMorphClass())
            ->where('recipient_id', $accountId)
            ->whereNull('channel')
            ->whereNull('category')
            ->whereNull('scope_type');
    }

    /** @param array<string, mixed> $attributes */
    private function restorePreference(array $attributes): void
    {
        if (CommunicationPreference::query()->whereKey($attributes['id'])->exists()) {
            return;
        }

        $preference = new CommunicationPreference;
        $preference->timestamps = false;
        $preference->forceFill($attributes);
        $preference->saveQuietly();
    }

    /** @param array<string, mixed> $attributes */
    private function restoreDestination(array $attributes): void
    {
        if (CommunicationDestination::query()->whereKey($attributes['id'])->exists()) {
            return;
        }

        $destination = new CommunicationDestination;
        $destination->timestamps = false;
        $destination->forceFill($attributes);
        $destination->saveQuietly();
    }

    /** @param array<string, mixed> $attributes */
    private function restoreInbox(array $attributes): void
    {
        if (NotificationInbox::query()->whereKey($attributes['id'])->exists()) {
            return;
        }

        $inbox = new NotificationInbox;
        $inbox->timestamps = false;
        $inbox->forceFill($attributes);
        $inbox->saveQuietly();
    }

    /** @param array<string, mixed> $attributes */
    private function belongsToAccount(array $attributes, string $accountId): bool
    {
        return is_string($attributes['id'] ?? null)
            && Str::isUuid($attributes['id'])
            && ($attributes['recipient_type'] ?? null) === $this->userMorphClass()
            && ($attributes['recipient_id'] ?? null) === $accountId;
    }

    private function userMorphClass(): string
    {
        return $this->userMorphType->morphClass();
    }
}
