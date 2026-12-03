<?php

declare(strict_types=1);

namespace App\Features\Places\Services;

use App\Features\Places\Actions\Spaces\AttachInstitutionSpaceAction;
use App\Features\Places\Actions\Spaces\DetachInstitutionSpaceAction;
use App\Features\Places\Api\InstitutionSpaceLinks;

/**
 * Implements the institution↔space bridge boundary through named actions.
 */
final readonly class InstitutionSpaceLinkService implements InstitutionSpaceLinks
{
    public function __construct(
        private AttachInstitutionSpaceAction $attachLink,
        private DetachInstitutionSpaceAction $detachLink,
    ) {}

    public function attach(string $institutionId, string $spaceId, ?int $capacity = null): void
    {
        $this->attachLink->handle($institutionId, $spaceId, $capacity);
    }

    public function attachMany(string $spaceId, array $links): void
    {
        $this->attachLink->handleMany($spaceId, $links);
    }

    public function detach(string $institutionId, string $spaceId): void
    {
        $this->detachLink->handle($institutionId, $spaceId);
    }

    public function detachMany(string $spaceId, array $institutionIds): void
    {
        $this->detachLink->handleMany($spaceId, $institutionIds);
    }

    public function deleteForSpace(string $spaceId): void
    {
        $this->detachLink->forSpace($spaceId);
    }

    public function deleteForInstitution(string $institutionId): void
    {
        $this->detachLink->forInstitution($institutionId);
    }
}
