<?php

declare(strict_types=1);

namespace App\Features\Communications\Services;

use AIArmada\Communications\Data\CommunicationContextData;
use AIArmada\Communications\Data\ManagedCommunicationSnapshot as PackageSnapshot;
use AIArmada\Communications\Enums\CommunicationCategory;
use AIArmada\Communications\Enums\CommunicationPriority;
use AIArmada\Communications\Features\Delivery\Actions\ManagedNotificationLifecycle;
use App\Features\Communications\Api\ManagedCommunicationSnapshot;
use App\Features\Communications\Api\ManagedDeliveryResolutionSnapshot;
use App\Features\Communications\Api\ManagedNotificationDelivery;
use App\Features\Communications\Api\ManagedNotificationDispatchRequest;
use App\Features\Communications\Notifications\ManagedNotification;
use App\Shared\Auth\AccountDirectory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ManagedNotificationDeliveryService implements ManagedNotificationDelivery
{
    public function __construct(
        private AccountDirectory $accounts,
        private ManagedNotificationLifecycle $lifecycle,
    ) {}

    public function adoptOrDispatch(ManagedNotificationDispatchRequest $request): ?ManagedCommunicationSnapshot
    {
        $recipient = $this->accounts->resolveNotifiable($request->recipientId);

        if (! $recipient instanceof Model) {
            return null;
        }

        return $this->toHostSnapshot($this->lifecycle->adoptOrDispatch(
            $recipient,
            new ManagedNotification($request->message),
            new ManagedNotification($request->redriveMessage),
            new CommunicationContextData(
                category: CommunicationCategory::from($request->category)->value,
                priority: CommunicationPriority::from($request->priority)->value,
                purpose: $request->purpose,
                subjectType: $request->subjectType,
                subjectId: $request->subjectId,
                timezone: $request->timezone,
                idempotencyKey: $request->idempotencyKey,
                metadata: $request->metadata,
            ),
            $request->now,
            $request->stalledMinutes,
        ));
    }

    public function snapshot(string $communicationId): ?ManagedCommunicationSnapshot
    {
        return $this->toHostSnapshot($this->lifecycle->snapshot($communicationId));
    }

    public function cancelBeforeSend(string $communicationId, string $reason): bool
    {
        return $this->lifecycle->cancelBeforeSend($communicationId, $reason);
    }

    public function resolveAmbiguousExternalDelivery(
        string $deliveryId,
        string $decision,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        ?string $providerMessageId = null,
        ?string $reason = null,
    ): ManagedDeliveryResolutionSnapshot {
        $this->assertActor($actorType, $actorId, $actorRole);

        $isSystem = $actorType === 'system' && $actorId === null && $actorRole === 'system';
        $isStaff = $actorType === 'user' && in_array($actorRole, ['staff', 'admin'], true);

        if (! $isSystem && ! $isStaff) {
            throw new InvalidArgumentException('Ambiguity resolution requires a staff/admin user or the system identity.');
        }

        $result = $this->lifecycle->resolveAmbiguousExternalDelivery(
            $deliveryId,
            $decision,
            $actorType,
            $actorId,
            $actorRole,
            $providerMessageId,
            $reason,
            auditKey: 'digest_mail_resolution',
        );

        return new ManagedDeliveryResolutionSnapshot($result->deliveryId, $result->status);
    }

    private function toHostSnapshot(?PackageSnapshot $snapshot): ?ManagedCommunicationSnapshot
    {
        return $snapshot instanceof PackageSnapshot ? new ManagedCommunicationSnapshot(
            communicationId: $snapshot->communicationId,
            queuedAt: $snapshot->queuedAt,
            channelStatuses: $snapshot->channelStatuses,
            hasDelivered: $snapshot->hasDelivered,
            hasInFlight: $snapshot->hasInFlight,
            hasAmbiguous: $snapshot->hasAmbiguous,
            allPreSend: $snapshot->allPreSend,
        ) : null;
    }

    private function assertActor(string $actorType, ?string $actorId, string $actorRole): void
    {
        if (! in_array($actorType, ['user', 'system'], true)) {
            throw new InvalidArgumentException('Actor type must be one of [user,system].');
        }

        if (! in_array($actorRole, ['member', 'staff', 'admin', 'system'], true)) {
            throw new InvalidArgumentException('Actor role must be one of [member,staff,admin,system].');
        }

        if ($actorType === 'system' && $actorId !== null) {
            throw new InvalidArgumentException('System actors must not carry an actor id.');
        }

        if ($actorType === 'user' && ($actorId === null || ! Str::isUuid($actorId))) {
            throw new InvalidArgumentException('User actors require an explicit UUID actor id.');
        }

        if ($actorType === 'user' && $actorRole === 'system') {
            throw new InvalidArgumentException('User actors must not use the system role.');
        }

        if ($actorType === 'system' && $actorRole !== 'system') {
            throw new InvalidArgumentException('System actors must use the system role.');
        }
    }
}
