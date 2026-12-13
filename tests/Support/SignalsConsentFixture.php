<?php

declare(strict_types=1);

namespace Tests\Support;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use AIArmada\Signals\Features\Ingestion\Api\ConsentAdministration;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use RuntimeException;

final class SignalsConsentFixture
{
    /** @param list<string> $purposes */
    public static function grant(array $purposes = ['analytics']): string
    {
        $propertyId = OwnerContext::withOwner(null, fn () => app(BrowserPropertyResolver::class)->resolve())?->id
            ?? throw new RuntimeException('No tracked property is configured for Signals tests.');
        $token = OwnerContext::withOwner(null, fn (): string => app(ConsentAdministration::class)->grant(
            $propertyId,
            (string) Str::uuid7(),
            $purposes,
            CarbonImmutable::now()->addYear(),
        ));

        app()->instance(ConsentTokenResolver::class, new readonly class($propertyId, $token) implements ConsentTokenResolver
        {
            public function __construct(private string $propertyId, private string $token) {}

            public function resolve(string $propertyId, array $payload): ?string
            {
                if ($propertyId !== $this->propertyId) {
                    return null;
                }

                return is_string($payload['consent_token'] ?? null) ? $payload['consent_token'] : $this->token;
            }
        });

        return $token;
    }

    public static function process(): void
    {
        OwnerContext::withOwner(null, fn (): array => app(ProcessSignalInbox::class)->run(100));
    }
}
