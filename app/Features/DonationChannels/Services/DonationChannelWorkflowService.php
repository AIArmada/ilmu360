<?php

declare(strict_types=1);

namespace App\Features\DonationChannels\Services;

use App\Features\DonationChannels\Actions\DeleteDonationChannelAction;
use App\Features\DonationChannels\Actions\DemoteDefaultDonationChannelsAction;
use App\Features\DonationChannels\Actions\DetachDonationChannelVerifierAction;
use App\Features\DonationChannels\Actions\RestoreDonationChannelVerifierAction;
use App\Features\DonationChannels\Actions\SaveDonationChannelAction;
use App\Features\DonationChannels\Actions\SyncInstitutionDonationChannelsAction;
use App\Features\DonationChannels\Actions\TransitionDonationChannelStatusAction;
use App\Features\DonationChannels\Api\DonationChannelWorkflow;
use App\Features\DonationChannels\Api\Enums\DonationChannelStatus;
use App\Features\DonationChannels\Models\DonationChannel;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

final readonly class DonationChannelWorkflowService implements DonationChannelWorkflow
{
    public function __construct(
        private TransitionDonationChannelStatusAction $transitionStatus,
        private DemoteDefaultDonationChannelsAction $demoteDefault,
        private SaveDonationChannelAction $saveChannel,
        private SyncInstitutionDonationChannelsAction $syncInstitutionChannels,
        private DetachDonationChannelVerifierAction $detachVerifier,
        private RestoreDonationChannelVerifierAction $restoreVerifier,
        private DeleteDonationChannelAction $deleteChannel,
    ) {}

    public function save(array $data, ?string $channelId = null): string
    {
        if ($channelId !== null && ! Str::isUuid($channelId)) {
            throw (new ModelNotFoundException)->setModel(DonationChannel::class, [$channelId]);
        }

        $channel = $channelId !== null ? DonationChannel::query()->findOrFail($channelId) : null;

        $saved = $this->saveChannel->handle($data, $channel);

        return (string) $saved->getKey();
    }

    public function saveForOwner(string $ownerType, string $ownerId, array $data, ?string $channelId = null): string
    {
        $this->assertOwner($ownerType, $ownerId);

        return DB::transaction(function () use ($ownerType, $ownerId, $data, $channelId): string {
            $this->lockOwner($ownerType, $ownerId);
            $channel = $channelId === null ? null : $this->lockedChannelForOwner($ownerType, $ownerId, $channelId);
            $saved = $this->saveChannel->handle(array_replace($data, [
                'donatable_type' => $ownerType,
                'donatable_id' => $ownerId,
            ]), $channel);

            return (string) $saved->getKey();
        });
    }

    public function deleteForOwner(string $ownerType, string $ownerId, string $channelId): void
    {
        $this->assertOwner($ownerType, $ownerId);

        DB::transaction(function () use ($ownerType, $ownerId, $channelId): void {
            if (! $this->deleteChannel->handle($this->lockedChannelForOwner($ownerType, $ownerId, $channelId))) {
                throw new RuntimeException('Donation channel deletion was vetoed.');
            }
        });
    }

    public function transition(string $channelId, string $status, ?string $verifierId = null): void
    {
        $channel = $this->findChannel($channelId);

        if (! $channel instanceof DonationChannel) {
            throw new LogicException('A new donation channel must be saved before it can transition.');
        }

        $resolved = DonationChannelStatus::tryFrom($status);

        if (! $resolved instanceof DonationChannelStatus) {
            throw new LogicException("Unknown donation channel status [{$status}].");
        }

        $this->transitionStatus->handle($channel, $resolved, $verifierId);
    }

    public function demoteDefault(string $channelId): void
    {
        $channel = $this->findChannel($channelId);

        if ($channel instanceof DonationChannel) {
            $this->demoteDefault->handle($channel);
        }
    }

    public function syncInstitution(string $institutionId, mixed $payload): void
    {
        $this->syncInstitutionChannels->handle($institutionId, $payload);
    }

    public function verifiedIdsForAccount(string $accountId): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        return array_values(DonationChannel::query()
            ->where('verified_by', $accountId)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function detachVerifier(string $accountId): void
    {
        $this->detachVerifier->handle($accountId);
    }

    public function restoreVerifier(string $accountId, array $channelIds): void
    {
        $this->restoreVerifier->handle($accountId, $channelIds);
    }

    public function delete(array $channelIds): int
    {
        $channelIds = array_values(array_unique(array_filter($channelIds, static fn (mixed $id): bool => Str::isUuid($id))));
        $deleted = 0;

        foreach (array_chunk($channelIds, 500) as $batch) {
            DonationChannel::query()->whereKey($batch)->eachById(function (DonationChannel $channel) use (&$deleted): void {
                if ($this->deleteChannel->handle($channel)) {
                    $deleted++;
                }
            }, 100);
        }

        return $deleted;
    }

    private function assertOwner(string $ownerType, string $ownerId): void
    {
        if (! in_array($ownerType, ['institution', 'person', 'event', 'organization'], true) || ! Str::isUuid($ownerId)) {
            throw (new ModelNotFoundException)->setModel(DonationChannel::class);
        }
    }

    private function lockOwner(string $ownerType, string $ownerId): void
    {
        $modelClass = MorphModelResolver::resolve($ownerType);
        $modelClass::query()->whereKey($ownerId)->lockForUpdate()->firstOrFail();
    }

    private function lockedChannelForOwner(string $ownerType, string $ownerId, string $channelId): DonationChannel
    {
        if (! Str::isUuid($channelId)) {
            throw (new ModelNotFoundException)->setModel(DonationChannel::class, [$channelId]);
        }

        return DonationChannel::query()
            ->where('donatable_type', $ownerType)
            ->where('donatable_id', $ownerId)
            ->whereKey($channelId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function findChannel(string $channelId): ?DonationChannel
    {
        return Str::isUuid($channelId) ? DonationChannel::query()->find($channelId) : null;
    }
}
