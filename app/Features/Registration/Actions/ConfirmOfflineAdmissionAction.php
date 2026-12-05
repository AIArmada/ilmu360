<?php

declare(strict_types=1);

namespace App\Features\Registration\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Commerce\Actions\ManageOfflineAdmissionAction;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionPaymentMethod;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionReceipt;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ConfirmOfflineAdmissionAction
{
    public function __construct(private ManageOfflineAdmissionAction $admissions) {}

    /** @return array{order_id: string, registration_id: string, pass_ids: list<string>, amount: int, currency: string} */
    public function confirm(
        string $eventId,
        string $orderId,
        string $actorId,
        string $paymentMethod = 'cash',
        ?string $paymentReference = null,
        ?string $notes = null,
    ): array {
        foreach ([$eventId, $orderId, $actorId] as $id) {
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
            ?? throw new InvalidArgumentException('Choose cash or bank transfer when confirming a pending admission.');

        return OwnerContext::withOwner(null, fn (): OfflineAdmissionReceipt => $this->admissions->confirm(
            eventId: $eventId,
            orderId: $orderId,
            actor: $actor,
            method: $method,
            paymentReference: $paymentReference,
            notes: $notes,
        ))->toArray();
    }
}
