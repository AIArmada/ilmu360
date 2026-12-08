<?php

declare(strict_types=1);

namespace App\Features\Institutions\Observers;

use App\Features\Institutions\Actions\EnforceSinglePrimaryInstitutionNameAction;
use App\Features\Institutions\Actions\Projection\InvalidateInstitutionNameDiscoveryAction;
use App\Features\Institutions\Models\InstitutionName;

final readonly class InstitutionNameObserver
{
    public function __construct(
        private EnforceSinglePrimaryInstitutionNameAction $primaryName,
        private InvalidateInstitutionNameDiscoveryAction $effects,
    ) {}

    public function saved(InstitutionName $name): void
    {
        $this->primaryName->handle($name);

        if ($name->wasRecentlyCreated || $name->wasChanged(['full_name', 'name_type', 'language_code', 'is_primary', 'institution_id'])) {
            $this->effects->handle();
        }
    }

    public function deleted(): void
    {
        $this->effects->handle();
    }
}
