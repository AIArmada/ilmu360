<?php

declare(strict_types=1);

// Late-arrival proof: an old outbound share delayed by a Signals
// outage is ingested AFTER a newer event already advanced the
// cursor. Normal draining must still project the old event exactly
// once without a manual reset; replays must not duplicate.

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use App\Features\Events\Models\Event;
use App\Features\ShareTracking\Api\CommittedShareSignals;
use App\Features\ShareTracking\Models\ShareCohortProjection;
use App\Features\ShareTracking\Services\CommittedShareSignalProducer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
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

function cslPayload(TestCase $testCase, User $user, string $url): array
{
    return $testCase->actingAs($user)->getJson(route('share.payload', [
        'url' => $url,
        'text' => 'Share this page',
        'title' => 'Shared Page',
    ]))->assertOk()->json();
}

function cslTrack(TestCase $testCase, User $user, string $token, string $provider): void
{
    $testCase->actingAs($user)->postJson(route('share.track'), [
        'provider' => $provider,
        'tracking_token' => $token,
    ])->assertNoContent();
}

function cslShare(TestCase $testCase, User $user, CarbonImmutable $at, ?string $url = null): AffiliateTouchpoint
{
    $payload = cslPayload($testCase, $user, $url ?? route('events.show', $testCase->event));

    Carbon::setTestNow(Carbon::parse($at->toIso8601String()));
    CommittedShareConsentFixture::grant();
    cslTrack($testCase, $user, (string) $payload['tracking_token'], 'copy_link');
    Carbon::setTestNow();

    return AffiliateTouchpoint::query()->where('touchpoint_type', 'outbound_share')->latest('touched_at')->firstOrFail();
}

it('projects a late older signal after a newer event drained, without reset', function (): void {
    $old = cslShare($this, $this->sharer, CarbonImmutable::parse('2026-05-10T08:00:00Z'));
    $receipt = SignalInbox::query()->withoutOwnerScope()->where('idempotency_key', CommittedShareSignalProducer::semanticKey((string) $old->getKey()))->sole();
    $receipt->update(['available_at' => CarbonImmutable::parse('2027-01-01T00:00:00Z')]);

    expect(CarbonImmutable::parse($old->touched_at)->toIso8601String())->toBe('2026-05-10T08:00:00+00:00')
        ->and(SignalEvent::query()->where('event_name', CommittedShareSignalProducer::EVENT_NAME)->count())->toBe(0);

    // Newer share ingests normally while the old source waits.
    $new = cslShare($this, $this->sharer, CarbonImmutable::parse('2026-05-11T08:00:00Z'));

    Carbon::setTestNow(Carbon::parse('2026-05-11T08:01:00Z'));
    CommittedShareConsentFixture::process();
    Carbon::setTestNow();

    expect(SignalEvent::query()->where('event_name', CommittedShareSignalProducer::EVENT_NAME)->count())->toBe(1);

    // Newer event drains first and advances the cursor past the old
    // occurrence time.
    $reader = app(CommittedShareSignals::class);

    expect($reader->drain(25))->toBe(['processed' => 1, 'projected' => 1, 'failed' => 0])
        ->and(ShareCohortProjection::query()->count())->toBe(1)
        ->and(ShareCohortProjection::query()->where('business_key', 'committed-share:'.$new->getKey())->count())->toBe(1);

    // Outage recovery ingests the old source late, with its original
    // occurrence time preserved behind the cursor.
    Carbon::setTestNow(Carbon::parse('2026-05-11T08:02:00Z'));
    $receipt->update(['available_at' => CarbonImmutable::now()]);
    CommittedShareConsentFixture::process();
    Carbon::setTestNow();
    $recovered = SignalEvent::query()->where('idempotency_key', $receipt->idempotency_key)->sole();

    expect(CarbonImmutable::parse($recovered->occurred_at)->toIso8601String())->toBe('2026-05-10T08:00:00+00:00')
        ->and($recovered->idempotency_key)->toBe('committed-share:'.$old->getKey())
        ->and(SignalEvent::query()->where('event_name', CommittedShareSignalProducer::EVENT_NAME)->count())->toBe(2);

    // Normal drain projects the late old event exactly once — no reset.
    expect($reader->drain(25))->toBe(['processed' => 1, 'projected' => 1, 'failed' => 0])
        ->and(ShareCohortProjection::query()->count())->toBe(2)
        ->and(ShareCohortProjection::query()->where('business_key', 'committed-share:'.$old->getKey())->count())->toBe(1);

    // Quiet drain is a verified no-op; replay and duplicate recovery
    // never duplicate the projection.
    expect($reader->drain(25))->toBe(['processed' => 0, 'projected' => 0, 'failed' => 0]);

    CommittedShareConsentFixture::process();
    $duplicate = SignalEvent::query()->where('idempotency_key', $receipt->idempotency_key)->sole();

    expect($duplicate->id)->toBe($recovered->id)
        ->and($reader->drain(25))->toBe(['processed' => 0, 'projected' => 0, 'failed' => 0])
        ->and(ShareCohortProjection::query()->count())->toBe(2);

    $reader->resetCursor();

    expect($reader->drain(25))->toBe(['processed' => 2, 'projected' => 2, 'failed' => 0])
        ->and(ShareCohortProjection::query()->count())->toBe(2);
});
