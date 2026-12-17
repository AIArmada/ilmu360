<?php

declare(strict_types=1);

namespace App\Features\References\Observers;

use AIArmada\References\Models\ReferenceContributor;
use App\Features\References\Actions\Projection\ReindexReferenceContributorEffectsAction;

final readonly class ReferenceContributorObserver
{
    public function __construct(private ReindexReferenceContributorEffectsAction $effects) {}

    public function saved(ReferenceContributor $contributor): void
    {
        $this->effects->saved($contributor);
    }

    public function deleted(ReferenceContributor $contributor): void
    {
        $this->effects->deleted($contributor);
    }
}
