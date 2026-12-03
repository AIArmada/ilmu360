<?php

declare(strict_types=1);

namespace App\Features\Rewards\Actions\GratitudeDigests;

use AIArmada\Rewards\Support\RewardLedgerEntries;
use App\Features\Communications\Api\ManagedNotificationDelivery;
use App\Features\Rewards\Support\RewardsModel;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * Cancel or recalculate pending digest material.
 *
 * Corrections call this with force=false: planned slots recompute over
 * their frozen window and categories — nothing left cancels, changed
 * material recalculates in place. Sending slots whose transport is
 * still pre-send are cancelled through the real communication cancel
 * contract, then likewise cancel or requeue with a fresh payload.
 * Sending slots with a delivered channel refuse (already delivered);
 * sending slots with ambiguous in-flight work (sending/accepted)
 * refuse (delivery in flight — reconcile first, never release
 * ambiguity as success or silently re-send).
 *
 * Operators call with force=true to cancel pending material outright
 * (still refusing delivered or ambiguous sends). Sent and cancelled
 * slots always refuse: history is never rewritten.
 */
final readonly class CancelRewardDigestAction
{
    use AsAction;

    public function __construct(private ManagedNotificationDelivery $communications) {}

    public function handle(
        Model|string $slot,
        string $reason,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        bool $force = false,
        ?CarbonInterface $decidedAt = null,
    ): Model {
        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);

        $isSystem = $actorType === 'system' && $actorId === null && $actorRole === 'system';
        $isStaff = $actorType === 'user' && in_array($actorRole, ['staff', 'admin'], true);

        if (! $isSystem && ! $isStaff) {
            throw new InvalidArgumentException('Digest cancellation requires a staff/admin user or the system identity.');
        }

        if ($reason === '' || mb_strlen($reason) > 191) {
            throw new InvalidArgumentException('Cancellation reason must be 1..191 characters.');
        }

        $slotId = $slot instanceof Model ? (string) $slot->getKey() : $slot;
        if (! Str::isUuid($slotId)) {
            throw new InvalidArgumentException('Unknown reward digest slot.');
        }

        $decided = $decidedAt instanceof CarbonInterface
            ? CarbonImmutable::parse($decidedAt)->setTimezone('UTC')
            : CarbonImmutable::now('UTC');

        return DB::transaction(function () use ($slotId, $reason, $force, $decided): Model {
            $locked = RewardsModel::digestSlotQuery()->whereKey($slotId)->lockForUpdate()->first();

            if (! $locked instanceof Model) {
                throw new InvalidArgumentException('Unknown reward digest slot.');
            }

            $status = (string) $locked->getAttribute('status');

            if ($status === RewardsModel::SLOT_SENT) {
                throw new InvalidArgumentException('Digest already sent; cancellation is closed.');
            }

            if ($status === RewardsModel::SLOT_CANCELLED) {
                throw new InvalidArgumentException('Digest already cancelled.');
            }

            $retiredTransport = $status === RewardsModel::SLOT_SENDING && $this->cancelSendingTransport($locked);

            if ($force) {
                $this->markCancelled($locked, $reason, $decided);

                return $locked->refresh();
            }

            $slotPayload = (array) ($locked->getAttribute('payload') ?? []);
            $window = (array) ($slotPayload['window'] ?? []);
            $from = CarbonImmutable::parse($window['from'] ?? $decided->toIso8601String())->setTimezone('UTC');
            $to = CarbonImmutable::parse($window['to'] ?? $decided->toIso8601String())->setTimezone('UTC');
            $categories = array_values(array_intersect(
                (array) ($locked->getAttribute('categories') ?? []),
                PlanRewardGratitudeDigestAction::CATEGORIES,
            ));

            $recomputed = PlanRewardGratitudeDigestAction::digestPayload(
                (string) $locked->getAttribute('recipient_id'), $categories === [] ? ['awards'] : $categories, $from, $to,
            );

            if (($recomputed['total'] ?? 0) <= 0) {
                $this->markCancelled($locked, $reason, $decided);

                return $locked->refresh();
            }

            // Material remains: recalculate in place (planned) or requeue
            // for redelivery with the fresh payload (sending transport
            // was cancelled above). Delivery bookkeeping survives.
            $delivery = $slotPayload['delivery'] ?? null;

            if ($retiredTransport) {
                $delivery ??= [];
                $delivery['generation'] = ((int) ($delivery['generation'] ?? 0)) + 1;
            }

            if ($delivery !== null) {
                $recomputed['delivery'] = $delivery;
            }

            if (! $locked->forceFill([
                'status' => RewardsModel::SLOT_PLANNED,
                'payload' => $recomputed,
            ])->save()) {
                throw new RuntimeException('Reward digest state could not be saved.');
            }

            return $locked->refresh();
        });
    }

    /**
     * Cancel one recipient's pending digest material after a correction.
     * Ambiguous or finished slots are left for reconcile; every other
     * pending slot cancels or recalculates. Returns the cancelled-or-
     * recalculated count.
     */
    public static function cancelPendingForRecipient(
        string $recipientType,
        string $recipientId,
        string $reason,
        CarbonImmutable $decided,
    ): int {
        if (! Str::isUuid($recipientId)) {
            return 0;
        }

        $slots = RewardsModel::digestSlotQuery()
            ->where('recipient_type', $recipientType)
            ->where('recipient_id', $recipientId)
            ->whereIn('status', [RewardsModel::SLOT_PLANNED, RewardsModel::SLOT_SENDING])
            ->select('id')
            ->lazyById(100);

        $count = 0;

        foreach ($slots as $slot) {
            try {
                self::run((string) $slot->getKey(), $reason, 'system', null, 'system', false, $decided);
                $count++;
            } catch (InvalidArgumentException) {
                // Delivered, ambiguous, or already finished: reconcile
                // arbitrates; the correction itself never fails.
            }
        }

        return $count;
    }

    private function cancelSendingTransport(Model $slot): bool
    {
        $communicationId = $slot->getAttribute('communication_id');
        if (! is_string($communicationId) || $communicationId === '') {
            return false;
        }

        return $this->communications->cancelBeforeSend($communicationId, 'digest-correction');
    }

    /**
     * @param  \App\Features\Rewards\Models\RewardDigestSlot  $slot
     */
    private function markCancelled(Model $slot, string $reason, CarbonImmutable $now): void
    {
        $payload = (array) ($slot->getAttribute('payload') ?? []);
        $payload['cancellation'] = ['at' => $now->toIso8601String(), 'reason' => $reason];

        if (! $slot->forceFill([
            'status' => RewardsModel::SLOT_CANCELLED,
            'payload' => $payload,
            'cancelled_at' => $now,
        ])->save()) {
            throw new RuntimeException('Reward digest state could not be saved.');
        }
    }
}
