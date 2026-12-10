<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Services;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Attribution\Queries\ReadTouchpoints;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\TrustedSignalAcceptance;
use App\Features\ShareTracking\Integrations\Signals\ResolveCommittedShareProperty;
use App\Features\ShareTracking\Support\CommittedShareSignal;
use App\Features\ShareTracking\Support\ShareTrackingMeasurement;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class CommittedShareSignalProducer
{
    public const string EVENT_NAME = CommittedShareSignal::EVENT_NAME;

    public const string EVENT_CATEGORY = 'shares';

    public const string TOUCHPOINT_TYPE = CommittedShareSignal::TOUCHPOINT_TYPE;

    public function __construct(
        private TrustedSignalAcceptance $acceptance,
        private ConsentTokenResolver $tokens,
        private ResolveCommittedShareProperty $property,
    ) {}

    public static function semanticKey(string $touchpointId): string
    {
        if ($touchpointId === '' || mb_strlen($touchpointId) > 150) {
            throw new InvalidArgumentException('Touchpoint id must be 1..150 characters.');
        }

        return 'committed-share:'.$touchpointId;
    }

    public function acceptNew(AffiliateTouchpoint $row): void
    {
        if (! $row->wasRecentlyCreated || (string) $row->touchpoint_type !== self::TOUCHPOINT_TYPE) {
            return;
        }

        $propertyId = $this->property->idOrNull();

        if ($propertyId === null) {
            return;
        }

        $token = $this->tokens->resolve($propertyId, []);

        if ($token === null) {
            return;
        }

        $eligible = OwnerContext::withOwner(null, static fn (): bool => app(ReadTouchpoints::class)->globalSelected(
            self::TOUCHPOINT_TYPE,
            [ShareTrackingProfile::memberMetadata(), ShareTrackingProfile::guestMetadata()],
        )->whereKey($row->getKey())->exists());

        if (! $eligible) {
            return;
        }

        $key = self::semanticKey((string) $row->getKey());
        $touched = CarbonImmutable::parse($row->touched_at)->setTimezone('UTC');

        $properties = [
            'cohort_week' => $touched->startOfWeek()->toDateString(),
            'occurred_day' => $touched->toDateString(),
            'definition_version' => ShareTrackingMeasurement::definitionVersion(),
        ];

        $channel = $row->channel;

        if (is_string($channel) && $channel !== '') {
            $properties['channel'] = $channel;
        }

        try {
            OwnerContext::withOwner(null, fn (): array => $this->acceptance->acceptTrusted($propertyId, [
                'consent_token' => $token,
                'event_name' => self::EVENT_NAME,
                'event_category' => self::EVENT_CATEGORY,
                'source_event_id' => $key,
                'idempotency_key' => $key,
                'occurred_at' => $touched->toIso8601String(),
                'properties' => $properties,
            ]));
        } catch (SignalConsentDenied) {
            return;
        }
    }
}
