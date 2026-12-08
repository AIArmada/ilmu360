<?php

declare(strict_types=1);

namespace App\Features\References\Actions\Projection;

use AIArmada\References\Models\ReferenceContributor;
use App\Features\References\Api\ReferenceWorkflow;

final readonly class ReindexReferenceContributorEffectsAction
{
    public function __construct(
        protected ReferenceWorkflow $referenceWorkflow,
        private InvalidateReferenceContributorDiscoveryAction $effects,
    ) {}

    public function saved(ReferenceContributor $contributor): void
    {
        $this->refreshFamily($contributor);
    }

    public function deleted(ReferenceContributor $contributor): void
    {
        $this->refreshFamily($contributor);
    }

    private function refreshFamily(ReferenceContributor $contributor): void
    {
        $this->effects->handle();

        $this->referenceWorkflow->reindexSearchFamily((string) $contributor->reference_id);
    }
}
