<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\AccountLifecycle;

use AIArmada\Affiliates\Features\Attribution\Actions\RestoreAttributionHistory;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Conversions\Actions\RestoreNonfinancialConversionHistory;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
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
    ) {}

    /** @return array<string, mixed> */
    public function snapshot(string $accountId): array
    {
        $user = User::query()->findOrFail($accountId);

        return OwnerContext::withOwner($user, function () use ($user): array {
            // Canonical owned share records only. An unmarked commercial
            // profile is never snapshotted, and financial rows are preserved
            // by non-deletion rather than snapshot replay.
            $config = OwnerScopeConfigFactory::forModelClass(Affiliate::class);
            $affiliate = Affiliate::query()
                ->where($config->ownerTypeColumn, $user->getMorphClass())
                ->where($config->ownerIdColumn, $user->getKey())
                ->get()
                ->first(fn (Affiliate $candidate): bool => ShareTrackingProfile::isMarkedMemberForOwner(
                    $candidate,
                    $user->getMorphClass(),
                    (string) $user->getKey(),
                ));

            if (! $affiliate instanceof Affiliate) {
                return [];
            }

            return [
                'affiliate' => $affiliate->getAttributes(),
                'links' => AffiliateLink::query()->where('affiliate_id', $affiliate->getKey())->get()->map(fn (AffiliateLink $link): array => $link->getAttributes())->all(),
                'attributions' => AffiliateAttribution::query()->where('affiliate_id', $affiliate->getKey())->get()->map(fn (AffiliateAttribution $attribution): array => $attribution->getAttributes())->all(),
                'touchpoints' => AffiliateTouchpoint::query()
                    ->where('affiliate_id', $affiliate->id)
                    ->get()
                    ->map(fn (AffiliateTouchpoint $touchpoint): array => $touchpoint->getAttributes())
                    ->all(),
                'conversions' => AffiliateConversion::query()->where('affiliate_id', $affiliate->getKey())->get()->map(fn (AffiliateConversion $conversion): array => $conversion->getAttributes())->all(),
            ];
        });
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

            // Marker plus owner match, validated before any write. A foreign
            // or tampered snapshot is skipped, never force-assigned.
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
            // A retained live finance/profile row is never overwritten from
            // a stale snapshot. It must still be the restored user's own
            // marked profile; a foreign row under this id is left untouched
            // and the share restore stops.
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
            };
        }
    }
}
