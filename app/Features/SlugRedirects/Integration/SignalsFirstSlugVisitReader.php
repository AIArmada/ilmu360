<?php

declare(strict_types=1);

namespace App\Features\SlugRedirects\Integration;

use AIArmada\CommerceSupport\Features\SlugRedirects\Api\FirstSlugVisitReader;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\BrowserProperty;
use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use AIArmada\Signals\Features\Ingestion\Api\FirstPathVisitRead;
use Carbon\CarbonImmutable;

final readonly class SignalsFirstSlugVisitReader implements FirstSlugVisitReader
{
    public function __construct(
        private BrowserPropertyResolver $properties,
        private FirstPathVisitRead $visits,
    ) {}

    public function firstVisitedAt(string $path): ?CarbonImmutable
    {
        return OwnerContext::withOwner(null, function () use ($path): ?CarbonImmutable {
            $property = $this->properties->resolve();

            if (! $property instanceof BrowserProperty) {
                return null;
            }

            return $this->visits->firstVisitedAt($property->id, $path);
        });
    }
}
