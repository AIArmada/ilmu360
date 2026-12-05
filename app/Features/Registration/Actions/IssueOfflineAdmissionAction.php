<?php

declare(strict_types=1);

namespace App\Features\Registration\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionParticipantInput;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionPaymentMethod;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionPaymentState;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionReceipt;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionService;
use App\Features\Registration\Api\AdmissionIssuance;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class IssueOfflineAdmissionAction implements AdmissionIssuance
{
    use AsAction;

    public function __construct(
        private OfflineAdmissionService $admissions,
        private ConfirmOfflineAdmissionAction $confirmAdmission,
    ) {}

    /**
     * @param  array<string, mixed>  $participant
     * @return array{order_id: string, registration_id: string, pass_ids: list<string>, amount: int, currency: string}
     */
    public function issue(
        string $eventId,
        string $ticketTypeId,
        array $participant,
        string $actorId,
        string $requestId,
        string $paymentState = 'confirmed',
        string $paymentMethod = 'cash',
        ?string $paymentReference = null,
        ?string $notes = null,
    ): array {
        foreach ([$eventId, $ticketTypeId, $actorId, $requestId] as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('Invalid offline admission identifier.');
            }
        }

        $eventClass = MorphModelResolver::resolve('event');
        $userClass = MorphModelResolver::resolve('user');
        $event = $eventClass::query()->findOrFail($eventId);

        /** @var Model&Authenticatable $actor */
        $actor = $userClass::query()->findOrFail($actorId);
        Gate::forUser($actor)->authorize('manageAdmissions', $event);

        $method = OfflineAdmissionPaymentMethod::tryFrom($paymentMethod)
            ?? throw new InvalidArgumentException('Choose a valid offline payment method.');

        $state = OfflineAdmissionPaymentState::tryFrom($paymentState)
            ?? throw new InvalidArgumentException('Choose a valid offline payment state.');

        return OwnerContext::withOwner(null, fn (): OfflineAdmissionReceipt => $this->admissions->issue(
            eventId: $eventId,
            ticketTypeId: $ticketTypeId,
            participant: OfflineAdmissionParticipantInput::fromArray($participant),
            actor: $actor,
            requestId: $requestId,
            paymentState: $state,
            method: $method,
            paymentReference: $paymentReference,
            notes: $notes,
            evidenceFingerprint: $this->evidenceFingerprint($participant),
        ))->toArray();
    }

    /** @return array{order_id: string, registration_id: string, pass_ids: list<string>, amount: int, currency: string} */
    public function confirm(
        string $eventId,
        string $orderId,
        string $actorId,
        string $paymentMethod = 'cash',
        ?string $paymentReference = null,
        ?string $notes = null,
    ): array {
        return $this->confirmAdmission->confirm($eventId, $orderId, $actorId, $paymentMethod, $paymentReference, $notes);
    }

    /** @param  array<string, mixed>  $participant */
    private function evidenceFingerprint(array $participant): string
    {
        $metadata = $participant['metadata'] ?? [];
        if (is_array($metadata)) {
            data_forget($metadata, 'event_checkout.agreement.accepted_at');
            data_forget($metadata, 'event_checkout.identity_document.value_encrypted');
        }

        return hash_hmac('sha256', json_encode($metadata, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }
}
