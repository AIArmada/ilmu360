<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions\Projection;

use AIArmada\Persons\Features\Titles\Models\Title;
use AIArmada\Persons\Features\Titles\Models\TitleAssignment;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Services\PersonSearchService;
use App\Shared\Cache\SelectionCatalog;

final readonly class SyncPersonTitleEffectsAction
{
    public function __construct(
        private PersonSearchService $personSearchService,
        private SelectionCatalog $selectionCatalogCache,
    ) {}

    public function saved(Title|TitleAssignment $model): void
    {
        if ($model instanceof Title) {
            $this->selectionCatalogCache->bustTitles();
            $this->syncTitle($model);

            return;
        }

        $this->syncPerson($model->titleable);
    }

    public function deleted(Title|TitleAssignment $model): void
    {
        if ($model instanceof Title) {
            $this->selectionCatalogCache->bustTitles();
            $this->syncTitle($model);

            return;
        }

        $this->syncPerson($model->titleable);
    }

    private function syncTitle(Title $title): void
    {
        $title->loadMissing('assignments.titleable');

        foreach ($title->assignments as $assignment) {
            $this->syncPerson($assignment->titleable);
        }
    }

    private function syncPerson(mixed $titleable): void
    {
        $person = $titleable instanceof Person ? $titleable->fresh() : null;

        if ($person instanceof Person) {
            $this->personSearchService->syncPersonRecord($person);
        }
    }
}
