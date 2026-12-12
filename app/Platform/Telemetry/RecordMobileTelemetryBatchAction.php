<?php

declare(strict_types=1);

namespace App\Platform\Telemetry;

use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Api\SignalIngestion;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\BrowserPayloadPolicy;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

final readonly class RecordMobileTelemetryBatchAction
{
    public function __construct(
        private SignalIngestion $ingestSignalEvent,
        private ProductSignalsClientContext $clientContext,
        private BrowserPayloadPolicy $payloadPolicy,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $events
     * @return array{client: array<string, string>, dropped_events: int, received_events: int, recorded_events: int}
     */
    public function handle(
        Request $request,
        ?User $user,
        ?string $anonymousId,
        ?string $sessionIdentifier,
        ?string $sessionStartedAt,
        array $events,
    ): array {
        $receivedEvents = count($events);
        $clientProperties = $this->clientContext->properties($request);
        $trackedProperty = TrackedProperty::query()
            ->withoutOwnerScope()
            ->whereNull('owner_type')
            ->whereNull('owner_id')
            ->where('slug', (string) config('signals.integrations.browser.tracked_property.slug', 'ilmu360'))
            ->first();

        if (! $trackedProperty instanceof TrackedProperty) {
            logger()->warning('Mobile telemetry accepted without a configured tracked property.', [
                'route_name' => $request->route()?->getName(),
                'received_events' => $receivedEvents,
            ]);

            return [
                'client' => $clientProperties,
                'dropped_events' => $receivedEvents,
                'received_events' => $receivedEvents,
                'recorded_events' => 0,
            ];
        }

        $recordedEvents = 0;
        $token = $request->header('X-Signals-Consent-Token');

        foreach ($events as $index => $event) {
            try {
                $this->payloadPolicy->assertEvent(
                    (string) $event['event_name'],
                    $event,
                );

                if (! is_string($token) || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
                    continue;
                }

                $this->ingestSignalEvent->handle((string) $trackedProperty->getKey(), $this->payloadForEvent(
                    request: $request,
                    user: $user,
                    anonymousId: $anonymousId,
                    sessionIdentifier: $sessionIdentifier,
                    sessionStartedAt: $sessionStartedAt,
                    event: $event,
                    clientProperties: $clientProperties,
                    batchIndex: $index + 1,
                ), trusted: false);

                $recordedEvents++;
            } catch (SignalConsentDenied) {
                continue;
            } catch (ValidationException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                report($exception);
                logger()->warning('Native mobile telemetry event dropped after ingestion failure.', [
                    'route_name' => $request->route()?->getName(),
                    'event_name' => $event['event_name'] ?? null,
                    'batch_index' => $index + 1,
                ]);
            }
        }

        return [
            'client' => $clientProperties,
            'dropped_events' => $receivedEvents - $recordedEvents,
            'received_events' => $receivedEvents,
            'recorded_events' => $recordedEvents,
        ];
    }

    /**
     * @param  array<string, string>  $clientProperties
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private function payloadForEvent(
        Request $request,
        ?User $user,
        ?string $anonymousId,
        ?string $sessionIdentifier,
        ?string $sessionStartedAt,
        array $event,
        array $clientProperties,
        int $batchIndex,
    ): array {
        return array_filter([
            'consent_token' => $request->header('X-Signals-Consent-Token'),
            'event_name' => $event['event_name'],
            'event_category' => $event['event_category'] ?? null,
            'external_id' => $user?->getKey(),
            'anonymous_id' => $anonymousId,
            'session_identifier' => $sessionIdentifier,
            'session_started_at' => $sessionStartedAt,
            'occurred_at' => $event['occurred_at'] ?? null,
            'path' => $event['path'] ?? null,
            'url' => $event['url'] ?? null,
            'referrer' => $event['referrer'] ?? null,
            'source' => $event['utm_source'] ?? null,
            'medium' => $event['utm_medium'] ?? null,
            'campaign' => $event['utm_campaign'] ?? null,
            'content' => $event['utm_content'] ?? null,
            'term' => $event['utm_term'] ?? null,
            'properties' => $this->eventProperties($request, $event, $clientProperties, $batchIndex),
        ], function (mixed $value): bool {
            if ($value === null || $value === '') {
                return false;
            }

            if (is_array($value)) {
                return $value !== [];
            }

            return true;
        });
    }

    /**
     * @param  array<string, string>  $clientProperties
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private function eventProperties(Request $request, array $event, array $clientProperties, int $batchIndex): array
    {
        $routeName = $request->route()?->getName();
        $properties = is_array($event['properties'] ?? null)
            ? $event['properties']
            : [];

        return array_filter([
            ...$properties,
            'route_name' => is_string($routeName) && $routeName !== '' ? $routeName : null,
            'request_method' => $request->getMethod(),
            'telemetry_channel' => 'native_mobile_api',
            'batch_index' => $batchIndex,
            ...$clientProperties,
        ], function (mixed $value): bool {
            if ($value === null || $value === '') {
                return false;
            }

            if (is_array($value)) {
                return $value !== [];
            }

            return true;
        });
    }
}
