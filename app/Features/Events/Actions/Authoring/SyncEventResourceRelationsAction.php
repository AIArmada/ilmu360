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
        $requestedRegistrationRequired = filter_var(
            $state['registration_required'] ?? false,
            FILTER_VALIDATE_BOOL,
            FILTER_NULL_ON_FAILURE,
        ) ?? false;
        $requestedRegistrationMode = $requestedRegistrationRequired
            ? RegistrationMode::Required->value
            : RegistrationMode::None->value;

        $currentRegistrationMode = $this->resolveRegistrationMode($event)->value;
        $currentRegistrationRequired = $this->resolveRegistrationRequired($event);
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
            'walk_in_allowed' => ! $registrationRequiredToPersist,
        ])->save()) {
            throw new RuntimeException('Event access policy was not saved.');
        }

        $rawLanguageIds = is_array($state['languages'] ?? null) ? $state['languages'] : [];

        $languageIds = array_values(array_filter($rawLanguageIds, is_string(...)));

        $event->syncLanguages($languageIds);

        $classificationState = [
            'domain_tags' => is_array($state['domain_tags'] ?? null) ? array_values($state['domain_tags']) : [],
            'discipline_tags' => is_array($state['discipline_tags'] ?? null) ? array_values($state['discipline_tags']) : [],
            'source_tags' => is_array($state['source_tags'] ?? null) ? array_values($state['source_tags']) : [],
            'issue_tags' => is_array($state['issue_tags'] ?? null) ? array_values($state['issue_tags']) : [],
            'taxonomy_term_ids' => is_array($state['taxonomy_term_ids'] ?? null) ? array_values($state['taxonomy_term_ids']) : [],
        ];
        if (array_key_exists('event_category_ids', $state)) {
            $classificationState['event_category_ids'] = is_array($state['event_category_ids']) ? array_values($state['event_category_ids']) : [];
        }
        $this->classifications->handle($event, $classificationState);

        if ($syncKeyPeople) {
            $this->syncKeyPeople->syncEvent(
                $event,
                is_array($state['persons'] ?? null) ? array_values(array_filter($state['persons'], is_string(...))) : [],
                $this->canonicalKeyPeople($state['other_key_people'] ?? []),
            );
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
