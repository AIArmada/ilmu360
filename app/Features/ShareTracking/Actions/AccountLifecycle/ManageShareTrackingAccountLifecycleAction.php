<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\AccountLifecycle;

use AIArmada\Affiliates\Features\Attribution\Actions\RestoreAttributionHistory;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Attribution\Queries\ReadAttributionHistory;
use AIArmada\Affiliates\Features\Conversions\Actions\RestoreNonfinancialConversionHistory;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Queries\ReadOwnedConversionHistory;
use AIArmada\Affiliates\Features\Identity\Actions\RestoreOwnedAffiliateHistory;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateHistoryRow;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use App\Models\User;
use Illuminate\Support\Str;
use LogicException;

final readonly class ManageShareTrackingAccountLifecycleAction
{
    public function __construct(
        private AffiliatesShareTrackingService $shareTracking,
        private RestoreOwnedAffiliateHistory $restoreProfile,
        private RestoreAttributionHistory $restoreAttribution,
        private RestoreNonfinancialConversionHistory $restoreConversion,
        private ReadAttributionHistory $attributionHistory,
        private ReadOwnedConversionHistory $conversionHistory,
    ) {}

    /** @return array<string, mixed> */
    public function snapshot(string $accountId): array
    {
        $user = User::query()->findOrFail($accountId);

        $connection = $user->getConnection();

        if ($connection !== (new Affiliate)->getConnection()) {
            throw new LogicException('Share history capture requires a shared account database connection.');
        }

        return OwnerContext::withOwner($user, fn (): array => $connection->transaction(function () use ($user): array {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $config = OwnerScopeConfigFactory::forModelClass(Affiliate::class);
            $affiliate = Affiliate::query()
                ->where($config->ownerTypeColumn, $user->getMorphClass())
                ->where($config->ownerIdColumn, $user->getKey())
                ->whereJsonContains('metadata', ShareTrackingProfile::memberMetadata())
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if (! $affiliate instanceof Affiliate
                || ! ShareTrackingProfile::isMarkedMemberForOwner($affiliate, $user->getMorphClass(), (string) $user->getKey())) {
                return [];
            }

            $reference = $affiliate->lifecycleReference();

            return [
                'affiliate' => $affiliate->getAttributes(),
                ...$this->attributionHistory->handle($reference),
                'conversions' => $this->conversionHistory->handle($reference),
            ];
        }));
    }

    public function detach(string $accountId): void
    {
        $this->shareTracking->deleteUserTracking(User::query()->findOrFail($accountId));
    }

    /** @param array<string, mixed> $record */
    public function restore(string $accountId, array $record): void
    {
        $user = User::query()->findOrFail($accountId);

        $connection = $user->getConnection();

        foreach ([new Affiliate, new AffiliateLink, new AffiliateAttribution, new AffiliateTouchpoint, new AffiliateConversion] as $model) {
            if ($model->getConnection() !== $connection) {
                throw new LogicException('Share history restoration requires a shared account database connection.');
            }
        }

        OwnerContext::withOwner($user, fn () => $connection->transaction(function () use ($record, $user): void {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $affiliateAttributes = $record['affiliate'] ?? null;

            if (! is_array($affiliateAttributes)) {
                return;
            }

            if (! $this->snapshotAffiliateBelongsToRestoredUser($user, $affiliateAttributes)) {
                return;
            }

            $affiliate = $this->restoreShareAffiliate($user, $affiliateAttributes);

            if (! $affiliate instanceof Affiliate) {
                return;
            }

            $affiliateId = (string) $affiliate->getKey();

            $this->restoreShareChildren($affiliate, AffiliateLink::class, $this->snapshotRowsForAffiliate($record['links'] ?? [], $affiliateId));
            $this->restoreShareChildren($affiliate, AffiliateAttribution::class, $this->snapshotRowsForAffiliate($record['attributions'] ?? [], $affiliateId));
            $this->restoreShareChildren($affiliate, AffiliateTouchpoint::class, $this->snapshotRowsForAffiliate($record['touchpoints'] ?? [], $affiliateId));
            $this->restoreShareChildren($affiliate, AffiliateConversion::class, $this->snapshotRowsForAffiliate($record['conversions'] ?? [], $affiliateId));
        }));
    }

    /**
     * @param  array<string, mixed>  $affiliateAttributes
     */
    private function snapshotAffiliateBelongsToRestoredUser(User $user, array $affiliateAttributes): bool
    {
        $config = OwnerScopeConfigFactory::forModelClass(Affiliate::class);

        if (($affiliateAttributes[$config->ownerTypeColumn] ?? null) !== $user->getMorphClass()
            || ($affiliateAttributes[$config->ownerIdColumn] ?? null) !== (string) $user->getKey()) {
            return false;
        }

        $metadata = $affiliateAttributes['metadata'] ?? null;

        if (is_string($metadata)) {
            $decoded = json_decode($metadata, true);
            $metadata = is_array($decoded) ? $decoded : null;
        }

        return is_array($metadata)
            && ($metadata[ShareTrackingProfile::MARKER_KEY] ?? null) === true
            && ($metadata[ShareTrackingProfile::KIND_KEY] ?? null) === ShareTrackingProfile::KIND_MEMBER;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function snapshotRowsForAffiliate(mixed $records, string $affiliateId): array
    {
        if (! is_array($records)) {
            return [];
        }

        $rows = [];

        foreach ($records as $row) {
            if (is_array($row) && ($row['affiliate_id'] ?? null) === $affiliateId) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function restoreShareAffiliate(User $user, array $attributes): ?Affiliate
    {
        $primaryKey = (new Affiliate)->getKeyName();
        $id = $attributes[$primaryKey] ?? null;

        if (! is_string($id) || ! Str::isUuid($id)) {
            return null;
        }

        $existing = Affiliate::query()->forOwner($user, includeGlobal: false)->whereKey($id)->lockForUpdate()->first();

        if ($existing instanceof Affiliate) {
            if (! ShareTrackingProfile::isMarkedMemberForOwner(
                $existing,
                $user->getMorphClass(),
                (string) $user->getKey(),
            )) {
                return null;
            }

            return $existing;
        }

        $reference = new AffiliateLifecycleReference($id, $user->getMorphClass(), (string) $user->getKey());

        if (! $this->restoreProfile->handle(new AffiliateHistoryRow($reference, $attributes))) {
            return null;
        }

        return Affiliate::query()->forOwner($user, includeGlobal: false)->find($id);
    }

    /**
     * @param  class-string<AffiliateLink|AffiliateAttribution|AffiliateTouchpoint|AffiliateConversion>  $modelClass
     * @param  array<int, mixed>  $records
     */
    private function restoreShareChildren(Affiliate $affiliate, string $modelClass, array $records): void
    {
        $reference = $affiliate->lifecycleReference();

        foreach ($records as $attributes) {
            if (! is_array($attributes)) {
                continue;
            }

            $row = new AffiliateHistoryRow($reference, $attributes);

            match ($modelClass) {
                AffiliateLink::class => $this->restoreAttribution->restoreLink($row),
                AffiliateAttribution::class => $this->restoreAttribution->restoreAttribution($row),
                AffiliateTouchpoint::class => $this->restoreAttribution->restoreTouchpoint($row),
                AffiliateConversion::class => $this->restoreConversion->handle($row),
                default => throw new LogicException('Unsupported share history record.'),
            };
        }
    }
}
