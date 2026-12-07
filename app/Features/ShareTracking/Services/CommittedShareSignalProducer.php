<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Services;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Attribution\Queries\ReadTouchpoints;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\IngestedSignalEvent;
use AIArmada\Signals\Features\Ingestion\Api\SignalIngestion;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use App\Features\ShareTracking\Integrations\Signals\ResolveCommittedShareProperty;
use App\Features\ShareTracking\Models\ShareCohortProjection;
use App\Features\ShareTracking\Support\CommittedShareSignal;
use App\Features\ShareTracking\Support\ShareTrackingMeasurement;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * THE committed-share Signals producer: the one named producer of
 * `share.committed_share` trusted Signals.
 *
 * Authority is the committed OUTBOUND share (an outbound_share
 * touchpoint row) — never downstream outcome receipts. Each committed
 * share produces exactly one trusted signal through the installed
 * Signals package ingestor under the semantic key
 * `committed-share:{touchpoint_id}`; the package deduplicates replays
 * to the same event, so retries and recovery apply once. Payloads are
 * coarse (channel, cohort week, occurred day, definition version) — no
 * actor ids, raw URLs, or subject detail.
 *
 * This producer records ONLY outbound shares. The package's own
 * attribution/conversion listeners record different named events and
 * are left untouched: no blind generic duplicate affiliate producer.
 *
 * Production runs through ProduceCommittedShareSignalJob after commit,
 * so a Signals outage retries the job and can never roll back the
 * already-committed share.
 */
final readonly class CommittedShareSignalProducer
{
    public const string EVENT_NAME = CommittedShareSignal::EVENT_NAME;

    public const string EVENT_CATEGORY = 'shares';

    public const string TOUCHPOINT_TYPE = CommittedShareSignal::TOUCHPOINT_TYPE;

    public function __construct(
        private SignalIngestion $ingestor,
        private ResolveCommittedShareProperty $property,
    ) {}

    public static function semanticKey(string $touchpointId): string
    {
        if ($touchpointId === '' || mb_strlen($touchpointId) > 150) {
            throw new InvalidArgumentException('Touchpoint id must be 1..150 characters.');
        }

        return 'committed-share:'.$touchpointId;
    }

    /** @return array{recovered: int, failed: int} */
    public function recoverMissing(int $limit = 25): array
    {
        $limit = clamp($limit, 1, 100);
        $propertyId = $this->property->id();

        $touchpoints = (new AffiliateTouchpoint)->getTable();
        $signals = (new SignalEvent)->getTable();
        $projections = (new ShareCohortProjection)->getTable();
        $grammar = DB::connection()->getQueryGrammar();
        $touchpointId = $grammar->wrap($touchpoints.'.id');
        $signalKey = $grammar->wrap($signals.'.idempotency_key');
        $projectionKey = $grammar->wrap($projections.'.business_key');

        $missing = OwnerContext::withOwner(null, static fn () => app(ReadTouchpoints::class)->globalSelected(
            self::TOUCHPOINT_TYPE,
            [ShareTrackingProfile::memberMetadata(), ShareTrackingProfile::guestMetadata()],
        ))
            ->whereNotExists(function ($query) use ($signals, $signalKey, $touchpointId, $propertyId): void {
                $query->selectRaw('1')->from($signals)
                    ->where($signals.'.tracked_property_id', $propertyId)
                    ->where($signals.'.event_name', self::EVENT_NAME)
                    ->where($signals.'.ingestion_source', SignalEvent::INGESTION_SOURCE_TRUSTED)
                    ->whereRaw("{$signalKey} = ? || CAST({$touchpointId} AS TEXT)", ['committed-share:']);
            })
            ->whereNotExists(function ($query) use ($projections, $projectionKey, $touchpointId): void {
                $query->selectRaw('1')->from($projections)
                    ->whereRaw("{$projectionKey} = ? || CAST({$touchpointId} AS TEXT)", ['committed-share:']);
            })
            ->orderBy($touchpoints.'.touched_at')
            ->orderBy($touchpoints.'.id')
            ->limit($limit)
            ->get();

        $recovered = 0;
        $failed = 0;

        foreach ($missing as $touchpoint) {
            try {
                $this->produce($touchpoint);
                $recovered++;
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
            }
        }

        return ['recovered' => $recovered, 'failed' => $failed];
    }

    public function produce(AffiliateTouchpoint|string $touchpoint): IngestedSignalEvent
    {
        $row = $touchpoint instanceof AffiliateTouchpoint
            ? $touchpoint
            : AffiliateTouchpoint::query()->whereKey($touchpoint)->first();

        if (! $row instanceof AffiliateTouchpoint) {
            throw new InvalidArgumentException('Unknown share touchpoint.');
        }

        if ((string) $row->touchpoint_type !== self::TOUCHPOINT_TYPE) {
            throw new InvalidArgumentException('Committed-share signals cover outbound shares only.');
        }

        $propertyId = $this->property->id();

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

        return OwnerContext::withOwner(null, fn (): IngestedSignalEvent => $this->ingestor->handle($propertyId, [
            'event_name' => self::EVENT_NAME,
            'event_category' => self::EVENT_CATEGORY,
            'source_event_id' => $key,
            'idempotency_key' => $key,
            'occurred_at' => $touched->toIso8601String(),
            'properties' => $properties,
        ], true));
    }
}
