<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions\Projection;

use AIArmada\Persons\Features\Titles\Models\TitleCategory;
use App\Shared\Cache\SelectionCatalog;

final readonly class InvalidateTitleCategoryCacheAction
{
    public function __construct(private SelectionCatalog $selectionCatalogCache) {}

    public function saved(TitleCategory $category): void
    {
        if ($category->wasRecentlyCreated || $category->wasChanged()) {
            $this->selectionCatalogCache->bustTitles();
        }
    }

    public function deleted(): void
    {
        $this->selectionCatalogCache->bustTitles();
    }
}
