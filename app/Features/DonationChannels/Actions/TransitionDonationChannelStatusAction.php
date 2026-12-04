<?php

declare(strict_types=1);

namespace App\Features\DonationChannels\Actions;

use App\Features\DonationChannels\Api\Enums\DonationChannelStatus;
use App\Features\DonationChannels\Models\DonationChannel;
use App\Platform\Models\MorphModelResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * Transition a persisted donation channel and record lifecycle timestamps.
 */
final readonly class TransitionDonationChannelStatusAction
{
    public function handle(DonationChannel $channel, DonationChannelStatus $status, ?string $verifierId = null): DonationChannel
    {
        MorphModelResolver::assert($channel, 'donation_channel');

        if (! $channel->exists) {
            throw new LogicException('A new donation channel must be saved before it can transition.');
        }

        if ($verifierId !== null && ! Str::isUuid($verifierId)) {
            throw new InvalidArgumentException('Invalid donation channel verifier identifier.');
        }

        return DB::transaction(function () use ($channel, $status, $verifierId): DonationChannel {
            $current = DonationChannel::query()->whereKey($channel->getKey())->lockForUpdate()->firstOrFail();

            return $this->transitionLocked($current, $status, $verifierId);
        });
    }

    private function transitionLocked(DonationChannel $channel, DonationChannelStatus $status, ?string $verifierId): DonationChannel
    {
        $currentStatus = $channel->getAttribute('status');

        if (! $currentStatus instanceof DonationChannelStatus) {
            throw new LogicException('A persisted donation channel must have a valid status before it can transition.');
        }

        if ($status === DonationChannelStatus::Verified) {
            $channel->setAttribute('verified_by', $channel->getAttribute('verified_by') ?? $verifierId ?? auth()->id());
        }

        if ($currentStatus === $status) {
            $now = CarbonImmutable::now();
            $this->applyStatusTimestamp($channel, $status, $now);
            $channel->setAttribute('last_state_change_at', $channel->getAttribute('last_state_change_at') ?? $now);

            if ($channel->isDirty()) {
                if (! $channel->save()) {
                    throw new RuntimeException('Donation channel status update was vetoed.');
                }
            }

            return $channel;
        }

        $now = CarbonImmutable::now();
        $channel->setAttribute('status', $status);
        $this->applyStatusTimestamp($channel, $status, $now, true);
        $channel->setAttribute('last_state_change_at', $now);
        if (! $channel->save()) {
            throw new RuntimeException('Donation channel status update was vetoed.');
        }

        return $channel;
    }

    private function applyStatusTimestamp(DonationChannel $channel, DonationChannelStatus $status, CarbonImmutable $at, bool $overwrite = false): void
    {
        $attribute = match ($status) {
            DonationChannelStatus::Verified => 'verified_at',
            DonationChannelStatus::Rejected => 'rejected_at',
            DonationChannelStatus::Inactive => 'inactive_at',
            default => null,
        };

        if ($attribute === null) {
            return;
        }

        if ($overwrite || $channel->getAttribute($attribute) === null) {
            $channel->setAttribute($attribute, $at);
        }
    }
}
