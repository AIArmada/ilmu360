<?php

declare(strict_types=1);

namespace App\Platform\Telemetry\EntryPoints\Http;

use App\Models\User;
use App\Platform\Http\FrontendController;
use App\Platform\Telemetry\EntryPoints\Http\Requests\StoreMobileTelemetryRequest;
use App\Platform\Telemetry\ProductSignalsClientContext;
use App\Platform\Telemetry\RecordMobileTelemetryBatchAction;
use App\Platform\Telemetry\UpdateMobileTelemetryConsentAction;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

#[Group('Telemetry', 'Native mobile telemetry endpoints for batching UI interaction events from real iOS, iPadOS, and Android clients. This surface is not for mobile web browsing; browser sessions should continue using the web signals tracker.')]
class MobileTelemetryController extends FrontendController
{
    #[Endpoint(
        title: 'Update native mobile analytics consent',
        description: 'Only after an explicit user choice, send decision allow or deny. Keep the opaque consent handle in secure device storage and supply it in X-Signals-Consent-Handle for renewal or withdrawal. For the shared Signals native SDK, resolve the returned batch_endpoint against the configured HTTPS API origin and supply write_key, consent_revision and consent_token to the client. Keep the token out of persisted telemetry queues. The token may also be sent in X-Signals-Consent-Token when collecting host-specific telemetry. A denial revokes the current grant; the native client must discard buffered events and the token.',
    )]
    public function updateConsent(
        Request $request,
        ProductSignalsClientContext $context,
        UpdateMobileTelemetryConsentAction $consent,
    ): JsonResponse {
        $origin = $context->explicitHeaderOrigin($request);

        if (! in_array($origin['origin'] ?? null, ['ios', 'ipados', 'android'], true)) {
            throw ValidationException::withMessages(['client_origin' => 'A native mobile origin header is required.']);
        }

        $decision = $request->validate(['decision' => ['required', 'in:allow,deny']])['decision'];

        return response()->json([
            'data' => $consent->handle($request, $decision === 'allow', $request->header('X-Signals-Consent-Handle')),
            'meta' => ['request_id' => $this->requestId($request)],
        ])->header('Cache-Control', 'private, no-store');
    }

    #[Endpoint(
        title: 'Record native mobile telemetry',
        description: 'Accepts batched UI interaction telemetry from real iOS, iPadOS, and Android app sessions. This endpoint is not for mobile web browsing. Send `X-Ilmu360-Client-Origin` with a native mobile origin, and include `anonymous_id or session_identifier` whenever the request is anonymous. Supply a valid property-scoped analytics consent grant in `X-Signals-Consent-Token` before collecting telemetry; absent or revoked consent records no events.',
    )]
    public function store(
        StoreMobileTelemetryRequest $request,
        RecordMobileTelemetryBatchAction $recordMobileTelemetryBatchAction,
    ): JsonResponse {
        $result = $recordMobileTelemetryBatchAction->handle(
            request: $request,
            user: $request->actor(),
            anonymousId: $request->anonymousId(),
            sessionIdentifier: $request->sessionIdentifier(),
            sessionStartedAt: $request->sessionStartedAt(),
            events: $request->eventsPayload(),
        );

        return response()->json([
            'message' => 'Mobile telemetry accepted.',
            'data' => [
                'received_events' => $result['received_events'],
                'recorded_events' => $result['recorded_events'],
                'dropped_events' => $result['dropped_events'],
                'authenticated' => $request->actor() instanceof User,
                'client' => $result['client'],
            ],
            'meta' => [
                'request_id' => $this->requestId($request),
            ],
        ], 202);
    }
}
