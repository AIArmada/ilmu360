<?php

declare(strict_types=1);

namespace Tests\Support;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentAdministration;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use App\Features\ShareTracking\Integrations\Signals\ResolveCommittedShareProperty;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final class CommittedShareConsentFixture
{
    public static function grant(): void
    {
        $propertyId = app(ResolveCommittedShareProperty::class)->id();
        $token = OwnerContext::withOwner(null, fn (): string => app(ConsentAdministration::class)->grant(
            $propertyId,
            (string) Str::uuid7(),
            ['analytics'],
            CarbonImmutable::now()->addYear(),
        ));

        app()->instance(ConsentTokenResolver::class, new class($propertyId, $token) implements ConsentTokenResolver
        {
            public function __construct(private readonly string $propertyId, private readonly string $token) {}

            public function resolve(string $propertyId, array $payload): ?string
            {
                if ($propertyId !== $this->propertyId) {
                    return null;
                }

                return is_string($payload['consent_token'] ?? null) ? $payload['consent_token'] : $this->token;
            }
        });
    }

    public static function process(): void
    {
        OwnerContext::withOwner(null, fn (): array => app(ProcessSignalInbox::class)->run(100));
    }
}
