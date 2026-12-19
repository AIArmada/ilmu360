<?php

declare(strict_types=1);

namespace App\Features\Contributions\Services;

use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Events\Api\ContributionProjection as EventContributionProjection;
use App\Features\Institutions\Api\ContributionProjection as InstitutionContributionProjection;
use App\Features\Persons\Api\ContributionProjection as PersonContributionProjection;
use App\Features\References\Api\ContributionProjection as ReferenceContributionProjection;
use Psr\Container\ContainerInterface;
use RuntimeException;

final readonly class ContributionProjectionResolver
{
    public function __construct(private ContainerInterface $container) {}

    public function resolve(string $entityType): EventContributionProjection|InstitutionContributionProjection|PersonContributionProjection|ReferenceContributionProjection
    {
        $projection = match (ContributionSubjectType::tryFrom($entityType)) {
            ContributionSubjectType::Event => EventContributionProjection::class,
            ContributionSubjectType::Institution => InstitutionContributionProjection::class,
            ContributionSubjectType::Person => PersonContributionProjection::class,
            ContributionSubjectType::Reference => ReferenceContributionProjection::class,
            default => throw new RuntimeException('Unsupported contribution entity type.'),
        };

        $resolved = $this->container->get($projection);

        if (! $resolved instanceof $projection) {
            throw new RuntimeException('Contribution projection contract resolved to an unsupported implementation.');
        }

        return $resolved;
    }
}
