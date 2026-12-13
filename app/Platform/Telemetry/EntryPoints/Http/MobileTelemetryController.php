<?php

declare(strict_types=1);

namespace App\Platform\Telemetry\EntryPoints\Http;

use App\Platform\Http\FrontendController;
use App\Platform\Telemetry\ProductSignalsClientContext;
use App\Platform\Telemetry\UpdateMobileTelemetryConsentAction;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

#[Group('Telemetry', 'Native mobile consent for the shared Signals SDK. Browser sessions use the browser consent and tracker.')]
class MobileTelemetryController extends FrontendController
{
    #[Endpoint(
        title: 'Update native mobile analytics consent',
        description: 'Only after an explicit user choice, send decision allow or deny. Keep the opaque consent handle in secure device storage and supply it in X-Signals-Consent-Handle for renewal or withdrawal. Authenticated native clients must use their current Sanctum bearer token; a handle is bound to its guest or bearer context. For the shared Signals native SDK, resolve the returned batch_endpoint against the configured HTTPS API origin and supply write_key, consent_revision and consent_token to the client. Keep the token out of persisted telemetry queues. Analytics consent does not authorize identity linkage. A separately explicit identity_linkage=true choice requires an authenticated bearer and a fresh opaque anonymous_id; the server derives the account reference from the authenticated account. Omit identity_linkage or set false for analytics-only. Rotate anonymous and session identifiers when changing identity purpose. An absent or blank consent handle is treated as omitted; a non-empty invalid handle is rejected with 422. Identity linkage refused by the consent authority returns 403 and rolls back the grant update. A denial revokes the current grant; the native client must revoke its SDK instance, discard buffered events and rotate identifiers before establishing a new context.',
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

        $validated = $request->validate([
            'decision' => ['required', 'in:allow,deny'],
            'identity_linkage' => ['sometimes', 'boolean'],
            'anonymous_id' => ['nullable', 'string', 'max:255', 'regex:/\\A[A-Za-z0-9._:-]+\\z/'],
        ]);

        $handle = $request->header('X-Signals-Consent-Handle');

        return response()->json([
            'data' => $consent->handle(
                $request,
                $validated['decision'] === 'allow',
                is_string($handle) && trim($handle) !== '' ? $handle : null,
                $request->boolean('identity_linkage'),
                $validated['anonymous_id'] ?? null,
            ),
            'meta' => ['request_id' => $this->requestId($request)],
        ])->header('Cache-Control', 'private, no-store');
    }
}
