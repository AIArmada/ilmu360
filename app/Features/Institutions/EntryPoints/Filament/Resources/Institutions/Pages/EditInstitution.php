<?php

namespace App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\Pages;

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Support\AddressFormState;
use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Institutions\Api\InstitutionWorkflow;
use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\InstitutionResource;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Models\InstitutionName;
use App\Models\User;
use App\Platform\Ui\Forms\AddressFields;
use App\Shared\Contributions\Support\RedirectsDirectoryEditsForReview;
use App\Shared\Submission\PublicSubmissionUiEvents;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;

class EditInstitution extends EditRecord
{
    use RedirectsDirectoryEditsForReview;

    #[\Override]
    protected static string $resource = InstitutionResource::class;

    #[\Override]
    protected function authorizeAccess(): void
    {
        $this->requireDirectoryPublishingPermission();

        parent::authorizeAccess();
    }

    protected function contributionSubjectRouteSegment(): string
    {
        return ContributionSubjectType::Institution->publicRouteSegment();
    }

    #[\Override]
    public function mount(int|string $record): void
    {
        OwnerContext::withOwner(null, function () use ($record): void {
            if (! $this->redirectDirectoryEditForReview($record)) {
                parent::mount($record);
            }
        });
    }

    #[\Override]
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->using(function (Model $record): bool {
                    app(InstitutionWorkflow::class)->delete([(string) $record->getKey()]);

                    return true;
                }),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    #[\Override]
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['names'] = $this->institutionRecord()->names()
            ->get()
            ->map(static fn (InstitutionName $name): array => [
                'name_type' => $name->name_type->value,
                'full_name' => $name->full_name,
                'language_code' => $name->language_code,
                'is_primary' => $name->is_primary,
            ])
            ->all();
        $data['address'] = $this->addressFormState($this->institutionRecord()->primaryAddress());

        return $data;
    }

    #[\Override]
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = $this->currentUser();

        if (! $actor instanceof User || ! $record instanceof Institution) {
            abort(403);
        }

        if (! $actor->canPublishDirectoryUpdates()) {
            $data['status'] = $record->getRawOriginal('status') ?? $record->status->value;
            $data['allow_public_event_submission'] = (bool) $record->getRawOriginal('allow_public_event_submission');
        }

        if (array_key_exists('address', $data) && is_array($data['address'])) {
            $data['address']['state_id'] ??= null;
            $data['address']['city_id'] ??= null;

            if ($data['address']['state_id'] === null) {
                $data['address']['state'] = null;
                $data['address']['city_id'] = null;
                $data['address']['city'] = null;
            }
        }

        $relationPayload = [];

        if (array_key_exists('contactMethods', $data)) {
            $relationPayload['contactMethods'] = $data['contactMethods'];
            unset($data['contactMethods']);
        }

        if (array_key_exists('socialProfiles', $data)) {
            $relationPayload['social_media'] = $data['socialProfiles'];
            unset($data['socialProfiles']);
        }

        return OwnerContext::withOwner(null, function () use ($data, $actor, $record, $relationPayload): Institution {
            $institutionId = app(InstitutionWorkflow::class)->saveFromAdmin(
                $data,
                (string) $actor->getKey(),
                (string) $record->getKey(),
            );

            app(InstitutionWorkflow::class)->syncRelations($institutionId, $relationPayload);

            return Institution::query()->findOrFail($institutionId);
        });
    }

    #[On(PublicSubmissionUiEvents::REFRESH_TOGGLE)]
    public function refreshPublicSubmissionToggleState(): void
    {
        OwnerContext::withOwner(null, function (): void {
            $this->institutionRecord()->refresh();
            $this->refreshFormData(['allow_public_event_submission']);
        });
    }

    private function institutionRecord(): Institution
    {
        $record = $this->getRecord();

        if (! $record instanceof Institution) {
            throw new \RuntimeException('Expected Filament record to be an Institution instance.');
        }

        return $record;
    }

    private function currentUser(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function addressFormState(?Address $address): array
    {
        $countryId = AddressFormState::normalizeLocationId($address?->country_id);

        return AddressFields::hydrateAddressFormState([
            'country_id' => $countryId,
            'state_id' => $address?->state_id,
            'city_id' => $address?->city_id,
            'state' => $address?->state,
            'city' => $address?->city,
            'area_assignments' => $address?->areaAssignments()->pluck('address_area_id', 'role')->all() ?? [],
            'line1' => $address?->line1,
            'line2' => $address?->line2,
            'postcode' => $address?->postcode,
            'latitude' => $address?->latitude,
            'longitude' => $address?->longitude,
            'google_maps_url' => $address?->google_maps_url,
            'google_place_id' => $address?->google_place_id,
            'google_feature_id' => $address?->google_feature_id,
            'google_cid' => $address?->google_cid,
            'google_entity_id' => $address?->google_entity_id,
        ]);
    }
}
