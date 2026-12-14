<?php

declare(strict_types=1);

namespace App\Features\Institutions\Actions;

use AIArmada\Addressing\Features\AddressLifecycle\Support\AddressFormState;
use App\Features\Discovery\Api\DiscoveryProjectionSync;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Api\InstitutionSubmissionAccess;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Support\InstitutionFacilities;
use App\Features\Membership\Api\MembershipCommands;
use App\Features\Membership\Api\MemberSubjectType;
use App\Platform\Media\MediaCollectionSync;
use App\Shared\Auth\AccountActor;
use App\Shared\Signals\SignalRecorder;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class SaveInstitutionAction
{
    use AsAction;

    public function __construct(
        private MembershipCommands $membershipCommands,
        private GenerateInstitutionSlugAction $generateInstitutionSlugAction,
        private MediaCollectionSync $mediaSyncService,
        private SignalRecorder $signals,
        private SyncInstitutionNamesAction $syncInstitutionNames,
        private SyncInstitutionRelationsAction $syncInstitutionRelations,
        private InstitutionSubmissionAccess $submissionAccess,
        private DiscoveryProjectionSync $projections,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, Model&AccountActor $actor, ?Institution $institution = null, string $validationErrorKey = 'allow_public_event_submission'): Institution
    {
        return DB::transaction(function () use ($data, $actor, $institution, $validationErrorKey): Institution {
            $creating = ! $institution instanceof Institution;
            $institution = $institution instanceof Institution
                ? $institution->newQuery()->whereKey($institution->getKey())->lockForUpdate()->firstOrFail()
                : new Institution;

            $previousFacilities = $creating ? null : $this->facilitiesValue($institution->getAttribute('own_facilities'));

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

            $currentPublicSubmission = $creating ? true : (bool) $institution->getAttribute('allow_public_event_submission');
            $requestedPublicSubmission = $creating
                ? true
                : (array_key_exists('allow_public_event_submission', $data) ? (bool) $data['allow_public_event_submission'] : $currentPublicSubmission);

            $attributes = [
                'type' => $this->institutionTypeValue($data['type'] ?? null) ?: $this->institutionTypeValue($institution),
                'name' => $this->normalizeRequiredString($data['name'] ?? $institution->getAttribute('name'), 'Institution'),
                'description' => $data['description'] ?? $institution->getAttribute('description'),
                'status' => $this->normalizeStatus($data['status'] ?? null, $institution, $creating),
            ];

            if (array_key_exists('facilities', $data)) {
                $attributes['facilities'] = $this->normalizeFacilities($data['facilities']);
            }

            $explicitSlug = null;

            if ($creating) {
                $attributes['slug'] = $this->generateInstitutionSlugAction->handle($attributes['name'], $address);
                $attributes['allow_public_event_submission'] = true;

                $institution->fill($attributes);
                if (! $institution->save()) {
                    throw new RuntimeException('Institution was not saved.');
                }
                $this->membershipCommands->assignOwner(
                    MemberSubjectType::Institution,
                    (string) $institution->getKey(),
                    (string) $actor->getKey(),
                );
            } else {
                $explicitSlug = array_key_exists('slug', $data) ? $this->normalizeOptionalString($data['slug']) : null;

                if ($explicitSlug !== null && $explicitSlug !== (string) $institution->getAttribute('slug')) {
                    $this->assertSlugAvailable($explicitSlug, $institution);
                    $attributes['slug'] = $explicitSlug;
                }

                $institution->fill($attributes);
                if (! $institution->save()) {
                    throw new RuntimeException('Institution was not saved.');
                }
            }

            if (array_key_exists('names', $data) && is_array($data['names'])) {
                $this->syncInstitutionNames->handle($institution, $data['names']);
            }

            $this->syncInstitutionRelations->handle($institution, Arr::only($data, ['address', 'contactMethods', 'social_media', 'donation_channels']));
            $this->syncMedia($institution, $data);

            if (! $creating) {
                $this->syncPublicSubmissionToggle($institution, $actor, $currentPublicSubmission, $requestedPublicSubmission, $validationErrorKey);
                $this->preserveExplicitSlug($institution, $explicitSlug);
            }

            if (array_key_exists('facilities', $data)) {
                $this->recordFacilitiesUpdatedAfterCommit($institution, $previousFacilities, $actor);
            }

            foreach (DB::table((string) config('events.database.tables.events', 'events'))->where('institution_id', (string) $institution->getKey())->pluck('id') as $linkedEventId) {
                $this->projections->enqueueEvent((string) $linkedEventId);
            }

            return $institution->fresh([
                'addresses',
                'contactMethods',
                'socialProfiles',
                'media',
            ]) ?? $institution;
        });
    }

    private function syncPublicSubmissionToggle(
        Institution $institution,
        Model&AccountActor $actor,
        bool $currentPublicSubmission,
        bool $requestedPublicSubmission,
        string $validationErrorKey,
    ): void {
        if ($requestedPublicSubmission === $currentPublicSubmission) {
            return;
        }

        $institutionId = (string) $institution->getKey();
        $actorId = (string) $actor->getKey();

        if ($requestedPublicSubmission) {
            $this->submissionAccess->unlock($institutionId, $actorId);

            return;
        }

        $eligibility = $this->submissionAccess->eligibility($institutionId);

        if (! $eligibility->eligible) {
            throw ValidationException::withMessages([
                $validationErrorKey => $eligibility->reasons,
            ]);
        }

        $this->submissionAccess->lock($institutionId, $actorId);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function syncMedia(Institution $institution, array $data): void
    {
        if (($data['clear_logo'] ?? false) === true) {
            $this->mediaSyncService->clearCollection($institution, 'logo');
        }

        if (($data['clear_cover'] ?? false) === true) {
            $this->mediaSyncService->clearCollection($institution, 'cover');
        }

        if (($data['clear_gallery'] ?? false) === true) {
            $this->mediaSyncService->clearCollection($institution, 'gallery');
        }

        $logo = $data['logo'] ?? null;
        $cover = $data['cover'] ?? null;
        $gallery = $data['gallery'] ?? null;

        $this->mediaSyncService->syncSingle(
            $institution,
            $logo instanceof UploadedFile ? $logo : null,
            'logo',
        );
        $this->mediaSyncService->syncSingle(
            $institution,
            $cover instanceof UploadedFile ? $cover : null,
            'cover',
        );
        $this->mediaSyncService->syncMultiple(
            $institution,
            is_array($gallery) ? $gallery : null,
            'gallery',
            replace: is_array($gallery),
        );
    }

    private function normalizeStatus(mixed $value, Institution $institution, bool $creating): InstitutionStatus
    {
        if ($value instanceof InstitutionStatus) {
            return $value;
        }

        if ($value === null) {
            if ($creating) {
                return InstitutionStatus::Pending;
            }

            $current = $institution->getAttribute('status');

            return $current instanceof InstitutionStatus ? $current : InstitutionStatus::Pending;
        }

        $status = InstitutionStatus::tryFrom($this->normalizeOptionalString($value) ?? '');

        if (! $status instanceof InstitutionStatus) {
            throw ValidationException::withMessages([
                'status' => __('The selected institution status is invalid.'),
            ]);
        }

        return $status;
    }

    /**
     * @return array<string, bool>|null
     */
    private function normalizeFacilities(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        $errors = InstitutionFacilities::validate($value);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $normalized = InstitutionFacilities::normalize($value);

        return $normalized === [] ? null : $normalized;
    }

    private function assertSlugAvailable(string $slug, Institution $institution): void
    {
        $taken = Institution::query()
            ->where('slug', $slug)
            ->whereKeyNot($institution->getKey())
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages([
                'slug' => __('The slug is already in use.'),
            ]);
        }
    }

    /**
     * @param  array<string, bool>|null  $previousFacilities
     */
    private function recordFacilitiesUpdatedAfterCommit(Institution $institution, ?array $previousFacilities, Model&AccountActor $actor): void
    {
        $currentFacilities = $this->facilitiesValue($institution->getAttribute('own_facilities'));

        if (! $this->facilitiesChanged($previousFacilities, $currentFacilities)) {
            return;
        }

        $request = request();
        $institutionId = (string) $institution->getKey();
        $actorId = (string) $actor->getKey();

        $institution->getConnection()->afterCommit(function () use ($institutionId, $previousFacilities, $currentFacilities, $actorId, $request): void {
            $previous = $previousFacilities ?? [];
            $current = $currentFacilities ?? [];

            $changed = [];

            foreach (array_unique([...array_keys($previous), ...array_keys($current)]) as $code) {
                if (($previous[$code] ?? null) !== ($current[$code] ?? null)) {
                    $changed[] = $code;
                }
            }

            sort($changed);

            if ($changed === []) {
                return;
            }

            $enabledCount = count(array_filter($current));

            $this->signals->record(
                eventName: 'admin.institution_facilities.updated',
                eventCategory: 'admin',
                actorId: $actorId,
                properties: [
                    'institution_id' => $institutionId,
                    'changed_codes' => $changed,
                    'enabled_count' => $enabledCount,
                    'disabled_count' => count($current) - $enabledCount,
                    'cleared' => $currentFacilities === null,
                ],
                request: $request,
            );
        });
    }

    /**
     * @param  array<string, bool>|null  $previousFacilities
     * @param  array<string, bool>|null  $currentFacilities
     */
    private function facilitiesChanged(?array $previousFacilities, ?array $currentFacilities): bool
    {
        $previous = $previousFacilities ?? [];
        $current = $currentFacilities ?? [];

        return array_any(array_unique([...array_keys($previous), ...array_keys($current)]), fn ($code) => ($previous[$code] ?? null) !== ($current[$code] ?? null));
    }

    private function preserveExplicitSlug(Institution $institution, ?string $explicitSlug): void
    {
        if ($explicitSlug === null) {
            return;
        }

        $institutionId = (string) $institution->getKey();

        $institution->getConnection()->afterCommit(function () use ($institutionId, $explicitSlug): void {
            DB::transaction(function () use ($institutionId, $explicitSlug): void {
                $fresh = Institution::query()->whereKey($institutionId)->lockForUpdate()->first();

                if (! $fresh instanceof Institution || $fresh->slug === $explicitSlug) {
                    return;
                }

                $this->assertSlugAvailable($explicitSlug, $fresh);

                if (! $fresh->forceFill(['slug' => $explicitSlug])->save()) {
                    throw new RuntimeException('Explicit institution slug save was vetoed after commit.');
                }
            });
        });
    }

    /**
     * @return array<string, bool>|null
     */
    private function facilitiesValue(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        return array_filter($value, is_bool(...));
    }

    private function normalizeOptionalString(mixed $value): ?string
    {
        if ($value instanceof BackedEnum) {
            return is_string($value->value) ? $value->value : null;
        }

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

    private function institutionTypeValue(mixed $value): string
    {
        if ($value instanceof Model) {
            $value = $value->getAttribute('type');
        }

        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        return is_string($value) ? $value : '';
    }
}
