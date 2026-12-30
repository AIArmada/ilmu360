<?php

namespace App\Features\Events\Actions\Authoring;

use AIArmada\Events\Data\RegistrationMode;
use AIArmada\Events\Features\Catalog\Models\Event as PackageEvent;
use AIArmada\Events\Features\Catalog\Models\EventAccessPolicy;
use App\Features\Registration\Api\AdmissionFacts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

class SyncEventResourceRelationsAction
{
    use AsAction;

    public function __construct(
        private readonly SyncEventKeyPeopleAction $syncKeyPeople,
        private readonly AdmissionFacts $admissionFacts,
        private readonly SyncEventClassificationsAction $classifications,
    ) {}

    /**
     * @param  \App\Features\Events\Models\Event  $event
     * @param  array<string, mixed>  $state
     * @return array{registration_mode: string, registration_mode_locked: bool}
     */
    public function handle(
        PackageEvent $event,
        array $state,
        bool $lockRegistrationMode = true,
        bool $syncKeyPeople = true,
    ): array {
        Validator::make($state, [
            'languages' => ['sometimes', 'array'],
            'languages.*' => ['required', 'uuid'],
            'registration_required' => ['sometimes', 'boolean'],
        ])->validate();

        return DB::transaction(function () use ($event, $state, $lockRegistrationMode, $syncKeyPeople): array {
            $event = $event->newQuery()->whereKey($event->getKey())->lockForUpdate()->firstOrFail();

            return $this->syncLocked($event, $state, $lockRegistrationMode, $syncKeyPeople);
        });
    }

    /**
     * @param  \App\Features\Events\Models\Event  $event
     * @param  array<string, mixed>  $state
     * @return array{registration_mode: string, registration_mode_locked: bool}
     */
    private function syncLocked(PackageEvent $event, array $state, bool $lockRegistrationMode, bool $syncKeyPeople): array
    {
        $eventHasRegistrations = $this->admissionFacts->hasRegistrations((string) $event->getKey());
        $currentRegistrationMode = $this->resolveRegistrationMode($event)->value;
        $currentRegistrationRequired = $this->resolveRegistrationRequired($event);
        $requestedRegistrationRequired = array_key_exists('registration_required', $state)
            ? (filter_var($state['registration_required'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $currentRegistrationRequired)
            : $currentRegistrationRequired;
        $explicitRegistrationMode = array_key_exists('registration_mode', $state) && is_string($state['registration_mode'])
            ? RegistrationMode::tryFrom($state['registration_mode'])
            : null;
        $requestedRegistrationMode = $explicitRegistrationMode instanceof RegistrationMode
            ? $explicitRegistrationMode->value
            : ($requestedRegistrationRequired === $currentRegistrationRequired
                ? $currentRegistrationMode
                : ($requestedRegistrationRequired ? RegistrationMode::Required->value : RegistrationMode::None->value));
        $registrationModeLocked = $lockRegistrationMode
            && $eventHasRegistrations
            && $requestedRegistrationMode !== $currentRegistrationMode;
        $registrationRequiredLocked = $eventHasRegistrations
            && $requestedRegistrationRequired !== $currentRegistrationRequired;

        $modeToPersist = $registrationModeLocked ? $currentRegistrationMode : $requestedRegistrationMode;
        $registrationRequiredToPersist = $registrationRequiredLocked
            ? $currentRegistrationRequired
            : $requestedRegistrationRequired;

        if (! $event->forceFill([
            'registration_mode' => $modeToPersist,
        ])->save()) {
            throw new RuntimeException('Event registration mode was not saved.');
        }

        $policy = $event->accessPolicy()->firstOrNew(['event_id' => $event->id]);

        if (! $policy->fill([
            'registration_required' => $registrationRequiredToPersist,
            'walk_in_allowed' => $policy->exists && $registrationRequiredToPersist === $currentRegistrationRequired
                ? $policy->walk_in_allowed
                : ! $registrationRequiredToPersist,
        ])->save()) {
            throw new RuntimeException('Event access policy was not saved.');
        }

        if (array_key_exists('languages', $state)) {
            $rawLanguageIds = is_array($state['languages'] ?? null) ? $state['languages'] : [];
            $languageIds = array_values(array_filter($rawLanguageIds, is_string(...)));
            $event->syncLanguages($languageIds);
        }

        $classificationState = array_intersect_key($state, array_flip([
            'event_category_ids',
            'domain_tags',
            'discipline_tags',
            'source_tags',
            'issue_tags',
            'taxonomy_term_ids',
        ]));

        if ($classificationState !== []) {
            $this->classifications->handle($event, $classificationState);
        }

        if ($syncKeyPeople) {
            $personIds = array_key_exists('persons', $state) && is_array($state['persons'])
                ? array_values(array_filter($state['persons'], is_string(...)))
                : null;
            $otherKeyPeople = array_key_exists('other_key_people', $state) && is_array($state['other_key_people'])
                ? $this->canonicalKeyPeople($state['other_key_people'])
                : null;

            $this->syncKeyPeople->syncEvent($event, $personIds, $otherKeyPeople);
        }

        return [
            'registration_mode' => $modeToPersist,
            'registration_mode_locked' => $registrationModeLocked,
        ];
    }

    /** @param  \App\Features\Events\Models\Event  $event */
    protected function resolveRegistrationMode(PackageEvent $event): RegistrationMode
    {
        return $event->resolvedRegistrationMode();
    }

    /** @param  \App\Features\Events\Models\Event  $event */
    protected function resolveRegistrationRequired(PackageEvent $event): bool
    {
        $accessPolicy = $event->accessPolicy;

        if (! $accessPolicy instanceof EventAccessPolicy) {
            return false;
        }

        return (bool) $accessPolicy->registration_required;
    }

    /** @return list<array<string, mixed>> */
    private function canonicalKeyPeople(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        return array_values(collect($rows)->filter(static fn (mixed $row): bool => is_array($row))->map(static fn (array $row): array => [
            'role_code' => $row['role_code'] ?? null,
            'involveable_type' => ($row['involveable_type'] ?? null) === 'person' ? 'person' : null,
            'involveable_id' => $row['involveable_id'] ?? null,
            'display_name' => $row['display_name'] ?? null,
            'visibility' => $row['visibility'] ?? 'public',
            'notes' => $row['notes'] ?? null,
        ])->all());
    }
}
