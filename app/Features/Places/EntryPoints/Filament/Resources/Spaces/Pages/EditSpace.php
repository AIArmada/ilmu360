<?php

declare(strict_types=1);

namespace App\Features\Places\EntryPoints\Filament\Resources\Spaces\Pages;

use AIArmada\FilamentCommerceSupport\Concerns\AuditsRelatedStateChanges;
use AIArmada\FilamentEvents\Resources\VenueSpaceResource\Pages\EditVenueSpace as PackageEditVenueSpace;
use App\Features\Institutions\Models\Institution;
use App\Features\Places\Api\SpaceWorkflow;
use App\Features\Places\EntryPoints\Filament\Resources\Spaces\SpaceResource;
use App\Features\Places\Models\Space;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;

class EditSpace extends PackageEditVenueSpace
{
    use AuditsRelatedStateChanges;

    #[\Override]
    protected static string $resource = SpaceResource::class;

    #[\Override]
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (! $record instanceof Space) {
            throw new \RuntimeException('Expected Filament record to be a Space instance.');
        }

        $spaceId = app(SpaceWorkflow::class)->saveFromAdmin($data, (string) Filament::auth()->id(), (string) $record->getKey());

        return Space::query()->findOrFail($spaceId);
    }

    #[\Override]
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->action(function (DeleteAction $action, Space $record): void {
                    app(SpaceWorkflow::class)->delete([(string) $record->getKey()], (string) Filament::auth()->id());

                    $action->success();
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
        $this->captureRelatedAuditSnapshot($this->spaceRecord());

        return $data;
    }

    protected function afterSave(): void
    {
        $this->auditRelatedStateChanges($this->spaceRecord(), 'relations_updated');
    }

    private function spaceRecord(): Space
    {
        $record = $this->getRecord();

        if (! $record instanceof Space) {
            throw new \RuntimeException('Expected Filament record to be a Space instance.');
        }

        return $record;
    }

    /**
     * @return array<string, list<array{id: string, name: string}>>
     */
    protected function getRelatedAuditSnapshot(Model $record): array
    {
        if (! $record instanceof Space) {
            return [];
        }

        return [
            'institutions' => array_values($record->institutions()
                ->orderBy('institutions.name')
                ->get(['institutions.id', 'institutions.name'])
                ->map(fn (Institution $institution): array => [
                    'id' => (string) $institution->getKey(),
                    'name' => $institution->name,
                ])
                ->all()),
        ];
    }
}
