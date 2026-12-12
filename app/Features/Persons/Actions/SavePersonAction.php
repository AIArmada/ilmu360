<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use AIArmada\Addressing\Features\AddressLifecycle\Support\AddressFormState;
use AIArmada\Persons\Enums\Gender;
use App\Features\Discovery\Api\DiscoveryProjectionSync;
use App\Features\Membership\Api\MembershipCommands;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Persons\Api\PersonSubmissionAccess;
use App\Features\Persons\Models\Person;
use App\Shared\Auth\AccountActor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * Save a person through the admin/API form path.
 */
final readonly class SavePersonAction
{
    use AsAction;

    public function __construct(
        private MembershipCommands $membershipCommands,
        private GeneratePersonSlugAction $generatePersonSlugAction,
        private SyncPersonMediaAction $syncPersonMedia,
        private SyncPersonRelationsAction $syncPersonRelations,
        private PersonSubmissionAccess $submissionAccess,
        private DiscoveryProjectionSync $projections,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(
        array $data,
        Model&AccountActor $actor,
        ?Person $person = null,
        string $validationErrorKey = 'allow_public_event_submission',
        bool $assignOwner = true,
    ): Person {
        return DB::transaction(function () use ($data, $actor, $person, $validationErrorKey, $assignOwner): Person {
            $creating = ! $person instanceof Person;
            $person = $person instanceof Person
                ? $person->newQuery()->whereKey($person->getKey())->lockForUpdate()->firstOrFail()
                : new Person;

            $address = is_array($data['address'] ?? null) ? $data['address'] : [];
            $addressProvided = array_key_exists('address', $data) && is_array($data['address'] ?? null);

            if ($addressProvided) {
                $countryProvided = AddressFormState::countrySelectionProvided($address);
                $address = AddressFormState::prepareAddressPersistenceData($address);

                if (! $countryProvided) {
                    throw ValidationException::withMessages([
                        'address.country_id' => __('The address country is required.'),
                    ]);
                }

                if (! is_string($address['country_id'] ?? null)) {
                    throw ValidationException::withMessages([
                        'address.country_id' => __('The selected country is invalid.'),
                    ]);
                }

                $data['address'] = $address;
            }

            $currentPublicSubmission = $creating ? true : (bool) $person->getAttribute('allow_public_event_submission');
            $requestedPublicSubmission = $creating
                ? true
                : (array_key_exists('allow_public_event_submission', $data) ? (bool) $data['allow_public_event_submission'] : $currentPublicSubmission);
            $attributes = [
                'name' => $this->normalizeRequiredString($data['name'] ?? $person->getAttribute('name'), 'Person'),
                'middle_name' => $this->normalizeOptionalString($data['middle_name'] ?? $person->getAttribute('middle_name')),
                'family_name' => $this->normalizeOptionalString($data['family_name'] ?? $person->getAttribute('family_name')),
                'gender' => $this->normalizeGender($data['gender'] ?? $person->getAttribute('gender') ?? null),
                'bio' => array_key_exists('bio', $data) ? $data['bio'] : $person->getAttribute('bio'),
                'status' => array_key_exists('status', $data)
                    ? (string) $data['status']
                    : ($creating ? 'pending' : (string) $person->getAttribute('status')),
            ];

            if (array_key_exists('is_featured', $data)) {
                $attributes['is_featured'] = (bool) $data['is_featured'];
            }

            if (array_key_exists('speaker_status', $data)) {
                $attributes['speaker_status'] = $data['speaker_status'];
            }

            if ($creating) {
                $attributes['slug'] = $this->generatePersonSlugAction->handle($attributes['name'], array_merge($data, [
                    'address' => $address,
                ]));
                $attributes['allow_public_event_submission'] = true;

                $person->fill($attributes);
                if (! $person->save()) {
                    throw new RuntimeException('Person was not saved.');
                }

                if ($assignOwner) {
                    $this->membershipCommands->assignOwner(
                        MemberSubjectType::Person,
                        (string) $person->getKey(),
                        (string) $actor->getKey(),
                    );
                }
            } else {
                $person->fill($attributes);
                if (! $person->save()) {
                    throw new RuntimeException('Person was not saved.');
                }
            }

            $this->syncPersonRelations->handle($person, Arr::only($data, [
                'address',
                'contactMethods',
                'social_media',
                'language_ids',
                'names',
                'institutions',
            ]));
            $this->syncPersonMedia->handle($person, $data);

            if (! $creating) {
                $this->syncPublicSubmissionToggle($person, $actor, $currentPublicSubmission, $requestedPublicSubmission, $validationErrorKey);
            }

            foreach (DB::table((string) config('events.database.tables.event_involvements', 'event_involvements'))
                ->where('involveable_type', 'person')
                ->where('involveable_id', (string) $person->getKey())
                ->pluck('event_id')
                ->unique() as $linkedEventId) {
                $this->projections->enqueueEvent((string) $linkedEventId);
            }

            return $person->fresh([
                'addresses',
                'contactMethods',
                'socialProfiles',
                'languages',
                'names',
                'institutions',
                'media',
            ]) ?? $person;
        });
    }

    private function syncPublicSubmissionToggle(
        Person $person,
        Model&AccountActor $actor,
        bool $currentPublicSubmission,
        bool $requestedPublicSubmission,
        string $validationErrorKey,
    ): void {
        if ($requestedPublicSubmission === $currentPublicSubmission) {
            return;
        }

        $personId = (string) $person->getKey();
        $actorId = (string) $actor->getKey();

        if ($requestedPublicSubmission) {
            $this->submissionAccess->unlock($personId, $actorId);

            return;
        }

        $eligibility = $this->submissionAccess->eligibility($personId);

        if (! $eligibility->eligible) {
            throw ValidationException::withMessages([
                $validationErrorKey => $eligibility->reasons,
            ]);
        }

        $this->submissionAccess->lock($personId, $actorId);
    }

    private function normalizeGender(mixed $value): string
    {
        if ($value instanceof Gender) {
            return $value->value;
        }

        if (is_string($value) && Gender::tryFrom($value) instanceof Gender) {
            return $value;
        }

        return Gender::Male->value;
    }

    private function normalizeOptionalString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function normalizeRequiredString(mixed $value, string $fallback): string
    {
        $normalized = $this->normalizeOptionalString($value);

        return $normalized ?? $fallback;
    }
}
