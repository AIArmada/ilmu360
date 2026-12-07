<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Integrations\Signals;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use RuntimeException;

final readonly class ResolveCommittedShareProperty
{
    public function __construct(private BrowserPropertyResolver $properties) {}

    public function id(): string
    {
        $property = OwnerContext::withOwner(null, fn () => $this->properties->resolve());

        return $property?->id ?? throw new RuntimeException('No tracked property is configured for committed-share signals.');
    }
}
