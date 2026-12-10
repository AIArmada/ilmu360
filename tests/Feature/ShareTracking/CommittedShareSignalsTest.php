<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\SignalIngestion;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use App\Features\Events\Models\Event;
use App\Features\ShareTracking\Api\CommittedShareSignals;
use App\Features\ShareTracking\Api\PendingShareEffects;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeType;
use App\Features\ShareTracking\Enums\ShareEffectStatus;
use App\Features\ShareTracking\Models\ShareCohortProjection;
use App\Features\ShareTracking\Models\ShareEffectReceipt;
use App\Features\ShareTracking\Models\ShareSignalReaderCursor;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Services\CommittedShareSignalProducer;
use App\Features\ShareTracking\Support\CommittedShareSignal;
use App\Models\User;
use App\Shared\ShareTracking\ShareRequestContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\CommittedShareConsentFixture;
use Tests\TestCase;

beforeEach(function (): void {
    $this->sharer = User::factory()->create();
    $this->event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    config(['share-tracking.reporting.reporting_start' => '2026-05-01']);
});

function cssPayload(TestCase $testCase, User $user, string $url): array
{
    return $testCase->actingAs($user)->getJson(route('share.payload', [
        'url' => $url,
        'text' => 'Share this page',
        'title' => 'Shared Page',
    ]))->assertOk()->json();
}

function cssTrack(TestCase $testCase, User $user, string $token, string $provider): void
{
    $testCase->actingAs($user)->postJson(route('share.track'), [
        'provider' => $provider,
        'tracking_token' => $token,
    ])->assertNoContent();
}

function cssLandingCookie(TestCase $testCase, string $sharedUrl): string
{
    $cookie = $testCase->followingRedirects()->get($sharedUrl)->assertOk()
        ->getCookie((string) config('share-tracking.cookie.name'));

    expect($cookie)->not->toBeNull();

    return (string) $cookie?->getValue();
}

function cssShare(TestCase $testCase, User $user, CarbonImmutable $at, ?string $url = null, bool $consent = true, bool $process = true): AffiliateTouchpoint
{
    $payload = cssPayload($testCase, $user, $url ?? route('events.show', $testCase->event));

    Carbon::setTestNow(Carbon::parse($at->toIso8601String()));

    try {
        if ($consent) {
            CommittedShareConsentFixture::grant();
        }

        cssTrack($testCase, $user, (string) $payload['tracking_token'], 'copy_link');

        if ($process) {
            CommittedShareConsentFixture::process();
        }
    } finally {
        Carbon::setTestNow();
    }

    return AffiliateTouchpoint::query()->where('touchpoint_type', 'outbound_share')->latest('touched_at')->firstOrFail();
}

it('produces one trusted signal per committed outbound share through the installed package', function (): void {
    $touchpoint = cssShare($this, $this->sharer, CarbonImmutable::parse('2026-05-10T08:00:00Z'));

    $events = SignalEvent::query()
        ->where('event_name', CommittedShareSignalProducer::EVENT_NAME)
        ->get();

    expect($events)->toHaveCount(1);

    $event = $events->sole();

    expect($event->ingestion_source)->toBe(SignalEvent::INGESTION_SOURCE_TRUSTED)
        ->and($event->event_category)->toBe(CommittedShareSignalProducer::EVENT_CATEGORY)
        ->and($event->idempotency_key)->toBe('committed-share:'.$touchpoint->getKey())
        ->and($event->source_event_id)->toBe('committed-share:'.$touchpoint->getKey())
        ->and(CarbonImmutable::parse($event->occurred_at)->toIso8601String())->toBe('2026-05-10T08:00:00+00:00')
        ->and($event->properties['channel'] ?? null)->toBe('copy_link')
        ->and($event->properties['cohort_week'] ?? null)->toBe('2026-05-04')
        ->and($event->properties['occurred_day'] ?? null)->toBe('2026-05-10')
        ->and($event->properties['definition_version'] ?? null)->not->toBeNull()
        ->and(array_keys($event->properties ?? []))->toEqualCanonicalizing(['channel', 'cohort_week', 'occurred_day', 'definition_version'])
        ->and((string) json_encode($event->properties))->not->toContain((string) $this->sharer->getKey());

    CommittedShareConsentFixture::process();

    expect(SignalEvent::query()->where('event_name', CommittedShareSignalProducer::EVENT_NAME)->count())->toBe(1)
        ->and(SignalInbox::query()->withoutOwnerScope()->where('idempotency_key', $event->idempotency_key)->sole()->status)->toBe('processed');
});

it('ignores visits and non-share touchpoints', function (): void {
    $payload = cssPayload($this, $this->sharer, route('events.show', $this->event));
    cssLandingCookie($this, (string) $payload['url']);

    expect(AffiliateTouchpoint::query()->where('touchpoint_type', 'visit')->count())->toBe(1)
        ->and(SignalEvent::query()->where('event_name', CommittedShareSignalProducer::EVENT_NAME)->count())->toBe(0);
});

it('preserves outbound shares without a configured property and never backfills them', function (): void {
    config(['signals.integrations.browser.tracked_property.auto_create' => false]);
    TrackedProperty::query()->delete();

    $touchpoint = cssShare($this, $this->sharer, CarbonImmutable::parse('2026-05-10T08:00:00Z'), consent: false);
    $key = CommittedShareSignalProducer::semanticKey((string) $touchpoint->getKey());

    expect(SignalInbox::query()->withoutOwnerScope()->where('idempotency_key', $key)->exists())->toBeFalse();

    config(['signals.integrations.browser.tracked_property.auto_create' => true]);
    CommittedShareConsentFixture::grant();
    $this->artisan('signals:drain-committed-shares')->assertSuccessful();

    expect(SignalEvent::query()->where('idempotency_key', $key)->exists())->toBeFalse()
        ->and(SignalInbox::query()->withoutOwnerScope()->where('idempotency_key', $key)->exists())->toBeFalse();
});

it('keeps accepted share telemetry durable until the worker processes it', function (): void {
    $touchpoint = cssShare($this, $this->sharer, CarbonImmutable::parse('2026-05-10T08:00:00Z'), process: false);
    $key = CommittedShareSignalProducer::semanticKey((string) $touchpoint->getKey());

    expect(SignalInbox::query()->withoutOwnerScope()->where('idempotency_key', $key)->sole()->status)->toBe('pending')
        ->and(SignalEvent::query()->where('idempotency_key', $key)->exists())->toBeFalse();

    Carbon::setTestNow(Carbon::parse('2026-05-10T08:01:00Z'));

    try {
        CommittedShareConsentFixture::process();
        CommittedShareConsentFixture::process();
    } finally {
        Carbon::setTestNow();
    }

    expect(SignalEvent::query()->where('idempotency_key', $key)->count())->toBe(1);
});

it('projects signals into cohort stages and resumes after partial drains', function (): void {
    $bareEvent = Event::factory()->create(['status' => 'approved', 'visibility' => 'public']);

    $first = cssShare($this, $this->sharer, CarbonImmutable::parse('2026-05-10T08:00:00Z'));
    $second = cssShare($this, $this->sharer, CarbonImmutable::parse('2026-05-11T08:00:00Z'), route('events.show', $bareEvent));

    // Accepted downstream evidence on the first share's link settles its
    // stage to participated at projection time. Landing and outcome share
    // one clock so the browser selection is live when the outcome lands.
    $payload = cssPayload($this, $this->sharer, route('events.show', $this->event));
    Carbon::setTestNow(Carbon::parse('2026-05-12T08:00:00Z'));
    $cookie = cssLandingCookie($this, (string) $payload['url']);

    $actor = User::factory()->create();
    $request = Request::create('/noop', 'GET');
    $request->cookies->set((string) config('share-tracking.cookie.name'), $cookie);
    app(AffiliatesShareTrackingService::class)->recordOutcome(
        ShareOutcomeType::EventCheckin,
        ShareOutcomeBusinessKey::for(ShareOutcomeType::EventCheckin, 'checkin:'.(Str::uuid())),
        null,
        $actor,
        ShareRequestContext::fromRequest($request),
        [],
        CarbonImmutable::parse('2026-05-12T08:00:00Z'),
    );
    Carbon::setTestNow();

    $reader = app(CommittedShareSignals::class);

    // Partial drain, as if the process crashed after one event.
    $partial = $reader->drain(1);

    expect($partial)->toBe(['processed' => 1, 'projected' => 1, 'failed' => 0])
        ->and(ShareCohortProjection::query()->count())->toBe(1);

    $resumed = $reader->drain(25);

    expect($resumed)->toBe(['processed' => 1, 'projected' => 1, 'failed' => 0])
        ->and(ShareCohortProjection::query()->count())->toBe(2);

    $stages = ShareCohortProjection::query()->pluck('stage', 'business_key')->all();

    // The link carrying the accepted outcome is participated; the bare
    // share stays observed. Nothing double-applied.
    expect($stages)->toHaveCount(2)
        ->and(collect($stages)->contains(ShareCohortProjection::STAGE_PARTICIPATED))->toBeTrue()
        ->and(collect($stages)->contains(ShareCohortProjection::STAGE_OBSERVED))->toBeTrue();

    $cursor = ShareSignalReaderCursor::query()->where('reader_name', CommittedShareSignal::READER_NAME)->firstOrFail();

    expect((int) $cursor->processed_total)->toBe(2);

    // A quiet drain is a verified no-op.
    expect($reader->drain(25))->toBe(['processed' => 0, 'projected' => 0, 'failed' => 0]);

    // Operator replay re-reads the retained log without duplicating.
    $reader->resetCursor();

    expect($reader->drain(25))->toBe(['processed' => 2, 'projected' => 2, 'failed' => 0])
        ->and(ShareCohortProjection::query()->count())->toBe(2);
});

it('skips poison signals loudly without stalling the pipeline', function (): void {
    $touchpoint = cssShare($this, $this->sharer, CarbonImmutable::parse('2026-05-10T08:00:00Z'));

    $property = TrackedProperty::query()->where('slug', 'ilmu360')->firstOrFail();

    app(SignalIngestion::class)->handle((string) $property->getKey(), [
        'event_name' => CommittedShareSignalProducer::EVENT_NAME,
        'event_category' => CommittedShareSignalProducer::EVENT_CATEGORY,
        'source_event_id' => 'garbage-without-prefix',
        'idempotency_key' => 'garbage-without-prefix',
        'occurred_at' => CarbonImmutable::parse('2026-05-11T08:00:00Z')->toIso8601String(),
        'properties' => [],
    ], true);

    app(SignalIngestion::class)->handle((string) $property->getKey(), [
        'event_name' => CommittedShareSignalProducer::EVENT_NAME,
        'event_category' => CommittedShareSignalProducer::EVENT_CATEGORY,
        'source_event_id' => 'committed-share:'.(Str::uuid()),
        'idempotency_key' => 'committed-share:'.(Str::uuid()),
        'occurred_at' => CarbonImmutable::parse('2026-05-12T08:00:00Z')->toIso8601String(),
        'properties' => [],
    ], true);

    $result = app(CommittedShareSignals::class)->drain(25);

    expect($result)->toBe(['processed' => 3, 'projected' => 1, 'failed' => 2])
        ->and(ShareCohortProjection::query()->where('business_key', 'committed-share:'.$touchpoint->getKey())->count())->toBe(1);

    // The cursor advanced past the poison: the pipeline is not wedged,
    // and the retained log still holds the evidence for replay.
    expect(app(CommittedShareSignals::class)->drain(25))->toBe(['processed' => 0, 'projected' => 0, 'failed' => 0])
        ->and(SignalEvent::query()->where('event_name', CommittedShareSignalProducer::EVENT_NAME)->count())->toBe(3);
});

it('keeps the generic dispatcher away from committed-share work, both directions', function (): void {
    cssShare($this, $this->sharer, CarbonImmutable::parse('2026-05-10T08:00:00Z'));

    // Signals live in the package log, not in effect receipts: the
    // dispatcher has nothing to steal and processes nothing.
    expect(ShareEffectReceipt::query()->count())->toBe(0)
        ->and(app(PendingShareEffects::class)->dispatch(50))->toBe(0);

    // A foreign effect row is explicitly not owned: ignored, never failed.
    $foreign = ShareEffectReceipt::query()->create([
        'effect_key' => 'mystery:css-1',
        'source_type' => 'test',
        'source_id' => 'css-1',
        'effect_type' => 'mystery',
        'status' => ShareEffectStatus::Pending,
        'payload' => ['conversion_id' => (string) Str::uuid(), 'link_id' => (string) Str::uuid()],
        'attempts' => 0,
    ]);

    expect(app(PendingShareEffects::class)->dispatch(50))->toBe(0)
        ->and($foreign->refresh()->status)->toBe(ShareEffectStatus::Pending);

    // Owned projection effects still dispatch: ownership is explicit,
    // not a blanket skip. Landing and outcome share one clock so the
    // browser selection is live when the outcome lands.
    $payload = cssPayload($this, $this->sharer, route('events.show', $this->event));
    Carbon::setTestNow(Carbon::parse('2026-05-12T08:00:00Z'));
    $cookie = cssLandingCookie($this, (string) $payload['url']);

    $actor = User::factory()->create();
    $request = Request::create('/noop', 'GET');
    $request->cookies->set((string) config('share-tracking.cookie.name'), $cookie);
    app(AffiliatesShareTrackingService::class)->recordOutcome(
        ShareOutcomeType::EventCheckin,
        ShareOutcomeBusinessKey::for(ShareOutcomeType::EventCheckin, 'checkin:'.(Str::uuid())),
        null,
        $actor,
        ShareRequestContext::fromRequest($request),
        [],
        CarbonImmutable::parse('2026-05-12T08:00:00Z'),
    );
    Carbon::setTestNow();

    expect(ShareEffectReceipt::query()->where('effect_type', 'projection')->where('status', ShareEffectStatus::Pending)->count())->toBe(1)
        ->and(app(PendingShareEffects::class)->dispatch(50))->toBe(1)
        ->and(ShareEffectReceipt::query()->where('effect_type', 'projection')->where('status', ShareEffectStatus::Succeeded)->count())->toBe(1)
        ->and($foreign->refresh()->status)->toBe(ShareEffectStatus::Pending);
});

it('projects only previously accepted outbound share telemetry', function (): void {
    $touchpoint = cssShare($this, $this->sharer, CarbonImmutable::parse('2026-05-10T08:00:00Z'), process: false);
    $key = CommittedShareSignalProducer::semanticKey((string) $touchpoint->getKey());

    expect(SignalEvent::query()->where('idempotency_key', $key)->exists())->toBeFalse();

    $this->artisan('signals:drain-committed-shares')->assertSuccessful();
    expect(ShareCohortProjection::query()->where('business_key', $key)->exists())->toBeFalse();

    Carbon::setTestNow(Carbon::parse('2026-05-10T08:01:00Z'));

    try {
        CommittedShareConsentFixture::process();
    } finally {
        Carbon::setTestNow();
    }

    $this->artisan('signals:drain-committed-shares')->assertSuccessful();
    $this->artisan('signals:drain-committed-shares')->assertSuccessful();

    expect(SignalEvent::query()->where('idempotency_key', $key)->count())->toBe(1)
        ->and(ShareCohortProjection::query()->where('business_key', $key)->count())->toBe(1);
});

it('never captures an old unconsented share after consent is granted', function (): void {
    $touchpoint = cssShare($this, $this->sharer, CarbonImmutable::parse('2026-05-10T08:00:00Z'), consent: false);
    $key = CommittedShareSignalProducer::semanticKey((string) $touchpoint->getKey());

    CommittedShareConsentFixture::grant();
    app(CommittedShareSignalProducer::class)->acceptNew($touchpoint->fresh());
    CommittedShareConsentFixture::process();
    $this->artisan('signals:drain-committed-shares')->assertSuccessful();

    expect(SignalInbox::query()->withoutOwnerScope()->where('idempotency_key', $key)->exists())->toBeFalse()
        ->and(SignalEvent::query()->where('idempotency_key', $key)->exists())->toBeFalse();
});

it('provisions the configured global property on a quiet scheduler run before any browser activity', function (): void {
    config([
        'signals.integrations.browser.enabled' => true,
        'signals.integrations.browser.tracked_property.auto_create' => true,
        'signals.integrations.browser.tracked_property.slug' => 'scheduler-property',
    ]);

    $other = OwnerContext::withOwner(null, fn (): TrackedProperty => TrackedProperty::query()->create([
        'name' => 'Unrelated Global Property',
        'slug' => 'unrelated-scheduler-property',
        'type' => 'website',
        'is_active' => true,
        'currency' => 'MYR',
        'timezone' => 'UTC',
    ]));

    expect(TrackedProperty::query()->globalOnly()->where('slug', 'scheduler-property')->exists())->toBeFalse();

    $this->artisan('signals:drain-committed-shares')->assertSuccessful();

    $property = TrackedProperty::query()->globalOnly()->where('slug', 'scheduler-property')->sole();

    expect($property->id)->not->toBe($other->id)
        ->and($property->owner_type)->toBeNull()
        ->and($property->owner_id)->toBeNull();

    $this->artisan('signals:drain-committed-shares')->assertSuccessful();

    expect(TrackedProperty::query()->globalOnly()->where('slug', 'scheduler-property')->sole()->id)->toBe($property->id);
});

it('keeps sharing operational without analytics consent', function (): void {
    $touchpoint = cssShare($this, $this->sharer, CarbonImmutable::parse('2026-05-10T08:00:00Z'), consent: false);
    $key = CommittedShareSignalProducer::semanticKey((string) $touchpoint->getKey());

    expect(SignalInbox::query()->withoutOwnerScope()->where('idempotency_key', $key)->exists())->toBeFalse()
        ->and(SignalEvent::query()->where('idempotency_key', $key)->exists())->toBeFalse();
});
