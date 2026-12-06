<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\AccountLifecycle;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Support\ShareTrackingFinance;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use App\Models\User;
use App\Shared\Contracts\AffiliateSnapshotPersistence;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

final readonly class ManageShareTrackingAccountLifecycleAction
{
    public function __construct(
        private AffiliatesShareTrackingService $shareTracking,
        private AffiliateSnapshotPersistence $snapshots,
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

            $this->restoreShareChildren(AffiliateLink::class, $this->snapshotRowsForAffiliate($record['links'] ?? [], $affiliateId));
            $this->restoreShareChildren(AffiliateAttribution::class, $this->snapshotRowsForAffiliate($record['attributions'] ?? [], $affiliateId));
            $this->restoreShareChildren(AffiliateTouchpoint::class, $this->snapshotRowsForAffiliate($record['touchpoints'] ?? [], $affiliateId));
            $this->restoreShareChildren(AffiliateConversion::class, $this->snapshotRowsForAffiliate($record['conversions'] ?? [], $affiliateId));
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

        // A missing profile is recreated disabled: no automatic reactivation
        // of referral tracking until an explicit authorized fresh activation.
        $attributes['deactivated_at'] ??= now()->toDateTimeString();

        if ((new Affiliate)->newQueryWithoutScopes()->whereKey($id)->exists()) {
            return null;
        }

        $restoredId = $this->snapshots->restoreProfile($attributes);

        return Affiliate::query()->forOwner($user)->find($restoredId);
    }

    /**
     * @param  class-string<AffiliateLink|AffiliateAttribution|AffiliateTouchpoint|AffiliateConversion>  $modelClass
     * @param  array<int, mixed>  $records
     */
    private function restoreShareChildren(string $modelClass, array $records): void
    {
        $primaryKey = (new $modelClass)->getKeyName();

        foreach ($records as $attributes) {
            if (! is_array($attributes)) {
                continue;
            }

            // Monetary conversions are preserved by non-deletion, never by
            // snapshot replay. A snapshot copy is skipped even when missing.
            if ($modelClass === AffiliateConversion::class
                && ShareTrackingFinance::isMonetaryConversionAttributes($attributes)) {
                continue;
            }

            $id = $attributes[$primaryKey] ?? null;

            if (! is_string($id) || ! Str::isUuid($id)) {
                continue;
            }

            $kind = match ($modelClass) {
                AffiliateLink::class => 'link',
                AffiliateAttribution::class => 'attribution',
                AffiliateTouchpoint::class => 'touchpoint',
                AffiliateConversion::class => 'conversion',
                default => throw new \LogicException('Unexpected affiliate snapshot model.'),
            };

            if ((new $modelClass)->newQueryWithoutScopes()->whereKey($id)->exists()) {
                continue;
            }

            if (! $this->snapshotChildReferencesMatch($modelClass, $attributes)) {
                continue;
            }

            $this->snapshots->restoreChild($kind, $this->sanitizeShareSnapshotAttributes($modelClass, $attributes));
        }
    }

    /**
     * @param  class-string<AffiliateLink|AffiliateAttribution|AffiliateTouchpoint|AffiliateConversion>  $modelClass
     * @param  array<string, mixed>  $attributes
     */
    private function snapshotChildReferencesMatch(string $modelClass, array $attributes): bool
    {
        $affiliateId = $attributes['affiliate_id'] ?? null;

        if (! is_string($affiliateId)) {
            return false;
        }

        $affiliate = Affiliate::query()->whereKey($affiliateId)->first();
        if (! $affiliate instanceof Affiliate) {
            return false;
        }

        if ($modelClass !== AffiliateLink::class
            && (($attributes['owner_type'] ?? null) !== $affiliate->owner_type
                || ($attributes['owner_id'] ?? null) !== $affiliate->owner_id)) {
            return false;
        }

        if ($modelClass === AffiliateLink::class) {
            return true;
        }

        $linkId = $attributes['affiliate_link_id'] ?? null;
        if ($linkId !== null && (! is_string($linkId) || ! Str::isUuid($linkId)
            || ! AffiliateLink::query()->whereKey($linkId)->where('affiliate_id', $affiliateId)->exists())) {
            return false;
        }

        $attributionId = $attributes['affiliate_attribution_id'] ?? null;
        if ($modelClass === AffiliateAttribution::class) {
            return true;
        }

        return $attributionId === null || (is_string($attributionId) && Str::isUuid($attributionId)
            && AffiliateAttribution::query()->whereKey($attributionId)
                ->where('affiliate_id', $affiliateId)
                ->where('owner_type', $affiliate->owner_type)
                ->where('owner_id', $affiliate->owner_id)
                ->exists());
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function sanitizeShareSnapshotAttributes(string $modelClass, array $attributes): array
    {
        if ($modelClass === AffiliateLink::class) {
            // Restored links stay disabled: the public token survives as an
            // identifier but earns nothing until a fresh activation.
            $attributes['deactivated_at'] ??= now()->toDateTimeString();
        }

        if ($modelClass === AffiliateAttribution::class) {
            // Expired/deleted private cookie capabilities are never restored
            // as usable capabilities: a missing or future expiry is clamped
            // to now while the historical ids/evidence are retained.
            $expiresAt = $attributes['expires_at'] ?? null;
            $isUsable = $expiresAt === null
                || ($expiresAt instanceof CarbonInterface && $expiresAt->isFuture())
                || (is_string($expiresAt) && strtotime($expiresAt) > time());

            if ($isUsable) {
                $attributes['expires_at'] = now()->toDateTimeString();
            }
        }

        return $attributes;
    }
}
