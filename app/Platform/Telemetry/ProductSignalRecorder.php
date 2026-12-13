<?php

declare(strict_types=1);

namespace App\Platform\Telemetry;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Api\BrowserProperty;
use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\IngestedSignalEvent;
use AIArmada\Signals\Features\Ingestion\Api\SignalIngestion;
use App\Shared\Signals\SignalRecorder;
use Illuminate\Http\Request;
use Throwable;

final readonly class ProductSignalRecorder implements SignalRecorder
{
    public function __construct(
        private SignalIngestion $ingestSignalEvent,
        private ProductSignalsClientContext $clientContext,
        private ProductSignalProperties $eventProperties,
        private BrowserPropertyResolver $properties,
        private ConsentTokenResolver $tokens,
    ) {}

    /**
     * @param  array<string, mixed>  $properties
     */
    public function record(
        string $eventName,
        string $eventCategory,
        ?string $actorId = null,
        array $properties = [],
        ?Request $request = null,
        ?string $anonymousId = null,
    ): ?IngestedSignalEvent {
        try {
            $trackedProperty = OwnerContext::withOwner(null, fn (): ?BrowserProperty => $this->properties->resolve());

            if (! $trackedProperty instanceof BrowserProperty) {
                return null;
            }

            $token = $this->tokens->resolve($trackedProperty->id, []);

            if ($token === null) {
                return null;
            }

            $payload = [
                'consent_token' => $token,
                'event_name' => $eventName,
                'event_category' => $eventCategory,
                'external_id' => $actorId,
                'anonymous_id' => $anonymousId ?? $this->resolveAnonymousId($request),
                'session_identifier' => $this->resolveSessionIdentifier($request),
                'path' => $this->resolvePath($request),
                'url' => $request?->fullUrl(),
                'referrer' => $request?->headers->get('referer'),
                'source' => $request?->query('utm_source'),
                'medium' => $request?->query('utm_medium'),
                'campaign' => $request?->query('utm_campaign'),
                'content' => $request?->query('utm_content'),
                'term' => $request?->query('utm_term'),
                'properties' => $this->normalizeProperties($eventName, $request, $properties),
            ];

            return OwnerContext::withOwner(null, fn (): IngestedSignalEvent => $this->ingestSignalEvent->handle($trackedProperty->id, $payload, trusted: true));
        } catch (SignalConsentDenied) {
            return null;
        } catch (Throwable $exception) {
            logger()->warning('Signals product telemetry skipped after ingestion failure.', [
                'event_name' => $eventName,
                'event_category' => $eventCategory,
                'route_name' => $request?->route()?->getName(),
                'exception' => $exception::class,
            ]);

            return null;
        }
    }

    private function resolveSessionIdentifier(?Request $request): ?string
    {
        if (! $request instanceof Request) {
            return null;
        }

        $cookieIdentifier = trim((string) $request->cookies->get((string) config('signals.integrations.browser.identifiers.session_cookie_name', 'sig_sid')));

        return $cookieIdentifier !== '' ? $cookieIdentifier : null;
    }

    private function resolveAnonymousId(?Request $request): ?string
    {
        if (! $request instanceof Request) {
            return null;
        }

        $cookieAnonymousId = trim((string) $request->cookies->get((string) config('signals.integrations.browser.identifiers.visitor_cookie_name', 'sig_vid')));

        return $cookieAnonymousId !== '' ? $cookieAnonymousId : null;
    }

    private function resolvePath(?Request $request): ?string
    {
        if (! $request instanceof Request) {
            return null;
        }

        $path = trim($request->path(), '/');

        return $path === '' ? '/' : '/'.$path;
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private function normalizeProperties(string $eventName, ?Request $request, array $properties): array
    {
        $routeName = $request?->route()?->getName();

        $context = array_filter([
            'route_name' => is_string($routeName) && $routeName !== '' ? $routeName : null,
            'request_method' => $request?->getMethod(),
            ...$this->clientContext->properties($request),
        ], fn (mixed $value): bool => $value !== null && $value !== '');

        return [
            ...$this->eventProperties->normalize($eventName, $properties),
            ...$context,
        ];
    }
}
