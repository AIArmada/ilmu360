<?php

declare(strict_types=1);

namespace App\Features\Registration\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Commerce\Actions\ManageOfflineAdmissionAction;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionPaymentMethod;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionReceipt;
use App\Features\Registration\Api\AdmissionIssuance;
use App\Features\ShareTracking\Api\ParticipationAttribution;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class IssueOfflineAdmissionAction implements AdmissionIssuance
{
    use AsAction;

    public function __construct(
        private ManageOfflineAdmissionAction $admissions,
        private ParticipationAttribution $attribution,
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
        string $paymentState = 'confirmed',
        string $paymentMethod = 'cash',
        ?string $paymentReference = null,
        ?string $notes = null,
    ): array {
        foreach ([$eventId, $ticketTypeId, $actorId] as $id) {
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

        return OwnerContext::withOwner(null, fn (): OfflineAdmissionReceipt => $this->admissions->issue(
            eventId: $eventId,
            ticketTypeId: $ticketTypeId,
            participant: $participant,
            actor: $actor,
            paymentState: $paymentState,
            method: $method,
            paymentReference: $paymentReference,
            notes: $notes,
            recorded: function (string $registrationId, array $normalizedParticipant) use ($eventId, $actorId, $userClass): void {
                $admissionActor = $this->resolveParticipantUser($normalizedParticipant, $userClass);
                $admissionActorId = $admissionActor instanceof Model ? (string) $admissionActor->getKey() : null;

                $this->attribution->recordFreeRegistration(
                    registrationId: $registrationId,
                    eventId: $eventId,
                    actorId: $admissionActorId,
                    guest: $admissionActorId === null,
                    request: new Request,
                    businessMetadata: [
                        'staff_issued' => true,
                        'offline_admission' => true,
                        'recorded_by_user_id' => $actorId,
                    ],
                );
            },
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

    /**
     * @param  array<string, mixed>  $participant
     * @param  class-string<Model&Authenticatable>  $userClass
     * @return (Model&Authenticatable)|null
     */
    private function resolveParticipantUser(array $participant, string $userClass): ?Model
    {
        $type = $participant['participant_type'] ?? null;
        $id = $participant['participant_id'] ?? null;

        if (! is_string($type) || ! is_string($id) || ! Str::isUuid($id)) {
            return null;
        }

        if ($type !== (new $userClass)->getMorphClass() && $type !== $userClass) {
            return null;
        }

        return $userClass::query()->whereKey($id)->first();
    }
}
