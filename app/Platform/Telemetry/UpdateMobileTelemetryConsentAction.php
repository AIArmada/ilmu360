<?php

declare(strict_types=1);

namespace App\Platform\Telemetry;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\BrowserProperty;
use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use AIArmada\Signals\Features\Ingestion\Api\ConsentAdministration;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Contracts\HasAbilities;
use Laravel\Sanctum\PersonalAccessToken;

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
        return DB::transaction(fn (): array => $this->update($request, $allow, $handle, $this->authorizationContext($request)));
    }

    /** @return array{allowed: bool, consent_handle: ?string, consent_token: ?string, consent_revision: ?string, write_key: ?string, batch_endpoint: ?string, expires_at: ?string} */
    private function update(Request $request, bool $allow, ?string $handle, string $context): array
    {
        return OwnerContext::withOwner(null, function () use ($request, $allow, $handle, $context): array {
            $property = $this->properties->resolve();
            abort_if(! $property instanceof BrowserProperty, 404);

            $subject = $handle === null
                ? ($context === 'guest' ? null : $this->authenticatedSubject($context))
                : $this->subject($property->id, $context, $handle);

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
            $handle ??= Crypt::encryptString('mobile-signals-consent:'.$property->id.':'.$context.':'.$subject);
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

    /** @param Closure(): void $revokeToken */
    public function withdrawForLogout(Request $request, Closure $revokeToken): void
    {
        DB::transaction(function () use ($request, $revokeToken): void {
            if ($request->bearerToken() !== null) {
                $subject = $this->authenticatedSubject($this->authorizationContext($request));

                OwnerContext::withOwner(null, function () use ($subject): void {
                    $property = $this->properties->resolve();

                    if ($property instanceof BrowserProperty) {
                        $this->consent->withdraw($property->id, $subject);
                    }
                });
            }

            $revokeToken();
        });
    }

    private function authenticatedSubject(string $context): string
    {
        return hash('sha256', 'mobile-signals-session:'.$context);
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

    private function authorizationContext(Request $request): string
    {
        $bearer = $request->bearerToken();

        if ($bearer === null) {
            return 'guest';
        }

        $user = $request->user('sanctum');
        abort_unless($user instanceof User, 401);

        /** @var HasAbilities|null $token */
        $token = $user->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken, 401);

        $locked = $token->newQuery()->whereKey($token->getKey())->lockForUpdate()->first();
        abort_if($locked === null, 401);

        $secret = str_contains($bearer, '|') ? substr($bearer, strpos($bearer, '|') + 1) : $bearer;
        abort_unless(hash_equals((string) $locked->token, hash('sha256', $secret)), 401);

        return hash('sha256', 'mobile-signals-bearer:'.$locked->token);
    }

    private function subject(string $propertyId, string $context, string $handle): string
    {
        if (strlen($handle) > 2048) {
            throw ValidationException::withMessages(['consent_handle' => 'Invalid mobile consent handle.']);
        }

        try {
            $decoded = Crypt::decryptString($handle);
        } catch (DecryptException) {
            throw ValidationException::withMessages(['consent_handle' => 'Invalid mobile consent handle.']);
        }

        $prefix = 'mobile-signals-consent:'.$propertyId.':'.$context.':';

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
