<?php

declare(strict_types=1);

namespace App\Platform\Telemetry;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\BrowserProperty;
use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use AIArmada\Signals\Features\Ingestion\Api\ConsentAdministration;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

final readonly class UpdateMobileTelemetryConsentAction
{
    public function __construct(
        private BrowserPropertyResolver $properties,
        private ConsentAdministration $consent,
        private ConsentRead $consentRead,
    ) {}

    /** @return array{allowed: bool, consent_handle: ?string, consent_token: ?string, consent_revision: ?string, write_key: ?string, batch_endpoint: ?string, expires_at: ?string} */
    public function handle(Request $request, bool $allow, ?string $handle): array
    {
        return OwnerContext::withOwner(null, function () use ($request, $allow, $handle): array {
            $property = $this->properties->resolve();
            abort_if(! $property instanceof BrowserProperty, 404);

            $subject = $handle === null ? null : $this->subject($property->id, $handle);

            if (! $allow) {
                if ($subject !== null) {
                    $this->consent->withdraw($property->id, $subject);
                }

                return [
                    'allowed' => false,
                    'consent_handle' => $handle,
                    'consent_token' => null,
                    'consent_revision' => null,
                    'write_key' => null,
                    'batch_endpoint' => null,
                    'expires_at' => null,
                ];
            }

            $subject ??= bin2hex(random_bytes(32));
            $handle ??= Crypt::encryptString('mobile-signals-consent:'.$property->id.':'.$subject);
            $expires = CarbonImmutable::now()->addDays(90);
            $token = $this->consent->grant($property->id, $subject, ['analytics'], $expires);
            $revision = $this->revisionFor($request, $property->id, $token);
            abort_if($revision === null, 409);

            return [
                'allowed' => true,
                'consent_handle' => $handle,
                'consent_token' => $token,
                'consent_revision' => $revision,
                'write_key' => $property->writeKey,
                'batch_endpoint' => route('signals.collect.browser-batch', absolute: false),
                'expires_at' => $expires->toIso8601String(),
            ];
        });
    }

    private function revisionFor(Request $request, string $propertyId, string $token): ?string
    {
        $key = 'signals.consent_token';
        $hadToken = $request->attributes->has($key);
        $previousToken = $request->attributes->get($key);
        $request->attributes->set($key, $token);

        try {
            return $this->consentRead->revision($propertyId);
        } finally {
            if ($hadToken) {
                $request->attributes->set($key, $previousToken);
            } else {
                $request->attributes->remove($key);
            }
        }
    }

    private function subject(string $propertyId, string $handle): string
    {
        if (strlen($handle) > 2048) {
            throw ValidationException::withMessages(['consent_handle' => 'Invalid mobile consent handle.']);
        }

        try {
            $decoded = Crypt::decryptString($handle);
        } catch (DecryptException) {
            throw ValidationException::withMessages(['consent_handle' => 'Invalid mobile consent handle.']);
        }

        $prefix = 'mobile-signals-consent:'.$propertyId.':';

        if (! str_starts_with($decoded, $prefix)) {
            throw ValidationException::withMessages(['consent_handle' => 'Invalid mobile consent handle.']);
        }

        $subject = substr($decoded, strlen($prefix));

        if (preg_match('/\A[a-f0-9]{64}\z/', $subject) !== 1) {
            throw ValidationException::withMessages(['consent_handle' => 'Invalid mobile consent handle.']);
        }

        return $subject;
    }
}
