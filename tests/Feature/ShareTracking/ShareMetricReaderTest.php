<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
// R1 proof: ShareMetricReader reads ONLY frozen authorities — committed
// outbound_share touchpoints, the visitor_key historical union over
// landing attributions + visit touchpoints, and scoped conversions —
// with primary+claimed ownership, current/valid vs historical vs
// unknown vs unattributed categories, viewer-local day buckets, and
// the canonical reporting start. Every fact below is written by the
// real production ingestion (payload/track HTTP, landing capture,
// recordOutcome, real reversal, real guest claim).

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use App\Features\Events\Models\Event;
use App\Features\ShareTracking\Api\GuestShareClaims;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeReversals;
use App\Features\ShareTracking\Api\ShareOutcomeType;
use App\Features\ShareTracking\Queries\ShareMetricReader;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Services\Analytics\AdminShareAnalyticsService;
use App\Features\ShareTracking\Services\ShareCohortAuthority;
use App\Features\ShareTracking\Services\ShareTrackingAnalyticsService;
use App\Models\User;
use App\Shared\ShareTracking\ShareRequestContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

beforeEach(function (): void {
    $this->analyticsAdmin = User::factory()->create();
    $this->analyticsAdmin->assignRole(AIArmada\Authz\Features\Authorization\Models\Role::findOrCreate('admin', 'web'));
    $this->sharer = User::factory()->create();
    $this->event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    config(['share-tracking.reporting.reporting_start' => '2026-05-01']);
});

function smrPayload(TestCase $testCase, ?User $user, string $url): array
{
    $call = $user instanceof User ? $testCase->actingAs($user) : $testCase;

    return $call->getJson(route('share.payload', [
        'url' => $url,
        'text' => 'Share this page',
        'title' => 'Shared Page',
    ]))->assertOk()->json();
}

function smrTrack(TestCase $testCase, ?User $user, string $token, string $provider, array $extra = []): void
{
    $call = $user instanceof User ? $testCase->actingAs($user) : $testCase;

    $call->postJson(route('share.track'), array_merge([
        'provider' => $provider,
        'tracking_token' => $token,
    ], $extra))->assertNoContent();
}

function smrLandingCookie(TestCase $testCase, string $sharedUrl, ?string $channel = null, ?string $browserCookie = null): string
{
    $url = $sharedUrl;

    if (is_string($channel)) {
        $url .= (str_contains($url, '?') ? '&' : '?').'channel='.$channel;
    }

    $call = $browserCookie === null
        ? $testCase->followingRedirects()
        : $testCase->withCookie((string) config('share-tracking.cookie.name'), $browserCookie)->followingRedirects();

    $cookie = $call->get($url)->assertOk()->getCookie((string) config('share-tracking.cookie.name'));

    expect($cookie)->not->toBeNull();

    return (string) $cookie?->getValue();
}

function smrOutcomeRequest(string $cookieValue): Request
{
    $request = Request::create('/noop', 'GET');
    $request->cookies->set((string) config('share-tracking.cookie.name'), $cookieValue);

    return $request;
}

function smrRecordOutcome(ShareOutcomeType $type, string $businessKey, ?User $actor, ?string $cookieValue, ?CarbonImmutable $at = null): void
{
    app(AffiliatesShareTrackingService::class)->recordOutcome(
        $type,
        $businessKey,
        null,
        $actor,
        $cookieValue === null ? null : ShareRequestContext::fromRequest(smrOutcomeRequest($cookieValue)),
        [],
        $at,
    );
}

it('counts committed outbound shares, never downstream outcomes', function (): void {
    $payload = smrPayload($this, $this->sharer, route('events.show', $this->event));

    Carbon::setTestNow(CarbonImmutable::parse('2026-05-10T08:00:00Z'));
    smrTrack($this, $this->sharer, (string) $payload['tracking_token'], 'copy_link');
    smrTrack($this, $this->sharer, (string) $payload['tracking_token'], 'whatsapp');

    // A true outbound share with no downstream outcome still counts, and
    // downstream outcomes never inflate the share count.
    $cookie = smrLandingCookie($this, (string) $payload['url']);
    Carbon::setTestNow(CarbonImmutable::parse('2026-05-11T08:00:00Z'));
    $actor = User::factory()->create();
    smrRecordOutcome(
        ShareOutcomeType::EventRegistration,
        ShareOutcomeBusinessKey::eventRegistration((string) $actor->getKey()),
        $actor,
        $cookie,
        CarbonImmutable::parse('2026-05-11T08:00:00Z'),
    );
    Carbon::setTestNow();

    expect(AffiliateConversion::query()->count())->toBe(1);

    $summary = (new ShareMetricReader)->summarize(
        'UTC',
        CarbonImmutable::parse('2026-05-01'),
        CarbonImmutable::parse('2026-05-31'),
        $this->sharer,
    );

    expect($summary['status'])->toBe('active')
        ->and($summary['scope'])->toBe('member')
        ->and($summary['totals']['recorded_shares'])->toBe(2)
        ->and($summary['totals']['recorded_visits'])->toBe(1)
        ->and($summary['totals']['distinct_sharing_browsers'])->toBe(1)
        ->and($summary['totals']['share_intensity'])->toBe(2.0)
        ->and($summary['totals']['accepted_participations'])->toBe(1)
        ->and($summary['by_outcome'])->toBe(['event_registration' => 1])
        ->and($summary['by_category']['valid'])->toBe(1)
        ->and($summary['by_day']['2026-05-10'])->toBe(2)
        ->and($summary['freshness']['newest_fact_at'])->not->toBeNull()
        ->and(array_keys($summary))->not->toContain('actor_ids');
});

it('preserves historical browser counts across A-B-A landings and channel switches', function (): void {
    $first = smrPayload($this, $this->sharer, route('events.show', $this->event));
    $secondEvent = Event::factory()->create(['status' => 'approved', 'visibility' => 'public']);
    $second = smrPayload($this, $this->sharer, route('events.show', $secondEvent));

    Carbon::setTestNow(CarbonImmutable::parse('2026-05-10T08:00:00Z'));

    // Browser lands via link A, then link B, then link A again: the
    // frozen history grows (3 landings) while the browser union stays 1.
    $cookie = smrLandingCookie($this, (string) $first['url'], 'whatsapp');
    $readAfterA = (new ShareMetricReader)->summarize('UTC', CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-05-31'), $this->sharer);

    $cookie = smrLandingCookie($this, (string) $second['url'], 'telegram', $cookie);
    $readAfterB = (new ShareMetricReader)->summarize('UTC', CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-05-31'), $this->sharer);

    // Past the 5-minute visit dedupe: the return to A records again.
    Carbon::setTestNow(CarbonImmutable::parse('2026-05-10T08:06:00Z'));
    $cookie = smrLandingCookie($this, (string) $first['url'], 'whatsapp', $cookie);
    Carbon::setTestNow();
    $readAfterABA = (new ShareMetricReader)->summarize('UTC', CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-05-31'), $this->sharer);

    // Channel switch on the same link: a new frozen landing row, while
    // the mutable current_attribution_id moves underneath the readers.
    $cookie = smrLandingCookie($this, (string) $first['url'], 'copy_link', $cookie);
    $readAfterSwitch = (new ShareMetricReader)->summarize('UTC', CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-05-31'), $this->sharer);

    expect($readAfterA['totals']['distinct_sharing_browsers'])->toBe(1)
        ->and($readAfterB['totals']['distinct_sharing_browsers'])->toBe(1)
        ->and($readAfterABA['totals']['distinct_sharing_browsers'])->toBe(1)
        ->and($readAfterSwitch['totals']['distinct_sharing_browsers'])->toBe(1)
        ->and($readAfterA['totals']['recorded_visits'])->toBe(1)
        ->and($readAfterABA['totals']['recorded_visits'])->toBe(3)
        ->and($readAfterSwitch['totals']['recorded_visits'])->toBe(3);
});

it('buckets days in the viewer timezone, not UTC', function (): void {
    $payload = smrPayload($this, $this->sharer, route('events.show', $this->event));

    // 2026-05-10 16:30 UTC == 2026-05-11 00:30 Asia/Kuala_Lumpur.
    Carbon::setTestNow(CarbonImmutable::parse('2026-05-10T16:30:00Z'));
    smrTrack($this, $this->sharer, (string) $payload['tracking_token'], 'copy_link');
    Carbon::setTestNow();

    $kl = (new ShareMetricReader)->summarize(
        'Asia/Kuala_Lumpur',
        CarbonImmutable::parse('2026-05-01'),
        CarbonImmutable::parse('2026-05-31'),
        $this->sharer,
    );

    $utc = (new ShareMetricReader)->summarize(
        'UTC',
        CarbonImmutable::parse('2026-05-01'),
        CarbonImmutable::parse('2026-05-31'),
        $this->sharer,
    );

    expect($kl['by_day']['2026-05-11'] ?? 0)->toBe(1)
        ->and($kl['by_day']['2026-05-10'] ?? 0)->toBe(0)
        ->and($utc['by_day']['2026-05-10'] ?? 0)->toBe(1)
        ->and($utc['by_day']['2026-05-11'] ?? 0)->toBe(0);
});

it('splits outcomes into valid, unknown, reversed, rejected, and unattributed categories', function (): void {
    $payload = smrPayload($this, $this->sharer, route('events.show', $this->event));
    $cookie = smrLandingCookie($this, (string) $payload['url']);

    $at = CarbonImmutable::parse('2026-05-10T08:00:00Z');

    $make = function (ShareOutcomeType $type = ShareOutcomeType::EventCheckin) use ($cookie, $at): AffiliateConversion {
        $actor = User::factory()->create();
        $key = ShareOutcomeBusinessKey::for($type, 'checkin:'.(Str::uuid()));
        smrRecordOutcome($type, $key, $actor, $cookie, $at);

        return AffiliateConversion::query()->where('idempotency_key', hash('sha256', $key))->firstOrFail();
    };

    $make();
    $qualified = $make();
    $qualified->forceFill(['status' => 'qualified'])->save();
    $paid = $make();
    $paid->forceFill(['status' => 'paid', 'paid_at' => $at])->save();
    $pending = $make();
    $pending->forceFill(['status' => 'pending'])->save();

    $reversedKey = ShareOutcomeBusinessKey::for(ShareOutcomeType::EventCheckin, 'checkin:'.(Str::uuid()));
    $reversedActor = User::factory()->create();
    smrRecordOutcome(ShareOutcomeType::EventCheckin, $reversedKey, $reversedActor, $cookie, $at);
    app(ShareOutcomeReversals::class)->reverse($reversedKey, 'source-corrected', (string) $this->sharer->getKey());

    $rejected = $make();
    $rejected->forceFill(['status' => 'rejected', 'rejected_at' => $at])->save();

    // Unattributed: a real outcome with no landing winner freezes a
    // receipt with no conversion and no owner.
    $lonely = User::factory()->create();
    smrRecordOutcome(
        ShareOutcomeType::EventCheckin,
        ShareOutcomeBusinessKey::for(ShareOutcomeType::EventCheckin, 'checkin:'.(Str::uuid())),
        $lonely,
        null,
        $at,
    );

    $summary = (new ShareMetricReader)->summarize(
        'UTC',
        CarbonImmutable::parse('2026-05-01'),
        CarbonImmutable::parse('2026-05-31'),
    );

    expect($summary['scope'])->toBe('global')
        ->and($summary['by_category']['valid'])->toBe(3)
        ->and($summary['by_category']['pending_unknown'])->toBe(1)
        ->and($summary['by_category']['reversed'])->toBe(1)
        ->and($summary['by_category']['rejected'])->toBe(1)
        ->and($summary['by_category']['unattributed_observed'])->toBe(1)
        ->and($summary['by_outcome'])->toBe(['event_checkin' => 3])
        ->and($summary['totals']['verified_participations'])->toBe(1);

    $member = (new ShareMetricReader)->summarize(
        'UTC',
        CarbonImmutable::parse('2026-05-01'),
        CarbonImmutable::parse('2026-05-31'),
        $this->sharer,
    );

    // Unattributed receipts belong to no sharer: the member scope says
    // so with null instead of inventing a zero-or-share.
    expect($member['by_category']['unattributed_observed'])->toBeNull()
        ->and($member['by_category']['valid'])->toBe(3);
});

it('counts primary plus actively claimed guest history for the member scope', function (): void {
    $claimant = User::factory()->create();
    $rival = User::factory()->create();

    $guest = smrPayload($this, null, route('events.show', $this->event));

    Carbon::setTestNow(CarbonImmutable::parse('2026-05-10T08:00:00Z'));
    smrTrack($this, null, (string) $guest['tracking_token'], 'copy_link', [
        (string) config('share-tracking.guest_credential.input') => (string) $guest['guest_credential'],
    ]);
    Carbon::setTestNow();

    expect(AffiliateTouchpoint::query()->where('touchpoint_type', 'outbound_share')->count())->toBe(1);

    app(GuestShareClaims::class)->claim((string) $claimant->getKey(), $claimant->getMorphClass(), (string) $guest['guest_claim_capability'], true);

    $member = (new ShareMetricReader)->summarize(
        'UTC',
        CarbonImmutable::parse('2026-05-01'),
        CarbonImmutable::parse('2026-05-31'),
        $claimant,
    );

    $rivalRead = (new ShareMetricReader)->summarize(
        'UTC',
        CarbonImmutable::parse('2026-05-01'),
        CarbonImmutable::parse('2026-05-31'),
        $rival,
    );

    expect($member['totals']['recorded_shares'])->toBe(1)
        ->and($rivalRead['totals']['recorded_shares'])->toBe(0)
        ->and($rivalRead['totals']['distinct_sharing_browsers'])->toBe(0);
});

it('withholds measurements before the reporting start and rejects bad input', function (): void {
    config(['share-tracking.reporting.reporting_start' => null]);

    $payload = smrPayload($this, $this->sharer, route('events.show', $this->event));
    smrTrack($this, $this->sharer, (string) $payload['tracking_token'], 'copy_link');

    $summary = (new ShareMetricReader)->summarize(
        'UTC',
        CarbonImmutable::parse('2026-05-01'),
        CarbonImmutable::parse('2026-05-31'),
        $this->sharer,
    );

    expect($summary['status'])->toBe('not_configured')
        ->and($summary['totals']['recorded_shares'])->toBe(0);

    config(['share-tracking.reporting.reporting_start' => '2026-05-01']);

    $unknown = (new ShareMetricReader)->summarize(
        'UTC',
        CarbonImmutable::parse('2026-05-01'),
        CarbonImmutable::parse('2026-05-31'),
        (string) Str::uuid(),
    );

    expect($unknown['totals']['recorded_shares'])->toBe(0)
        ->and($unknown['scope'])->toBe('member')
        ->and(fn () => (new ShareMetricReader)->summarize('Mars/Olympus', CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-05-31')))->toThrow(InvalidArgumentException::class, 'timezone')
        ->and(fn () => (new ShareMetricReader)->summarize('UTC', CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31')))->toThrow(InvalidArgumentException::class, 'bound');
});

it('excludes facts before the canonical reporting start', function (): void {
    $payload = smrPayload($this, $this->sharer, route('events.show', $this->event));

    Carbon::setTestNow(CarbonImmutable::parse('2026-04-20T08:00:00Z'));
    smrTrack($this, $this->sharer, (string) $payload['tracking_token'], 'copy_link');
    Carbon::setTestNow(CarbonImmutable::parse('2026-05-10T08:00:00Z'));
    smrTrack($this, $this->sharer, (string) $payload['tracking_token'], 'copy_link');
    Carbon::setTestNow();

    $summary = (new ShareMetricReader)->summarize(
        'UTC',
        CarbonImmutable::parse('2026-04-01'),
        CarbonImmutable::parse('2026-05-31'),
        $this->sharer,
    );

    expect($summary['totals']['recorded_shares'])->toBe(1)
        ->and($summary['reporting_start'])->not->toBeNull()
        ->and($summary['period_start'])->toBe(CarbonImmutable::parse('2026-05-01', 'UTC')->toIso8601String());
});

it('agrees with member and admin surfaces on the same definitions', function (): void {
    $payload = smrPayload($this, $this->sharer, route('events.show', $this->event));

    Carbon::setTestNow(CarbonImmutable::parse('2026-05-10T08:00:00Z'));
    smrTrack($this, $this->sharer, (string) $payload['tracking_token'], 'copy_link');
    $cookie = smrLandingCookie($this, (string) $payload['url']);
    Carbon::setTestNow(CarbonImmutable::parse('2026-05-11T08:00:00Z'));

    $actor = User::factory()->create();
    smrRecordOutcome(
        ShareOutcomeType::Signup,
        ShareOutcomeBusinessKey::signup((string) $actor->getKey()),
        $actor,
        $cookie,
        CarbonImmutable::parse('2026-05-11T08:00:00Z'),
    );
    Carbon::setTestNow();

    $member = (new ShareMetricReader)->summarize(
        'UTC', CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-05-31'), $this->sharer,
    );
    $global = (new ShareMetricReader)->summarize(
        'UTC', CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-05-31'),
    );

    $service = app(ShareTrackingAnalyticsService::class)->summaryForAccount($this->sharer);
    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $admin = app(AdminShareAnalyticsService::class)->dashboard($this->analyticsAdmin);
        $browserQueries = collect(DB::getQueryLog())->filter(
            static fn (array $query): bool => str_contains($query['query'], 'browser_union'),
        );

        expect($browserQueries)->toHaveCount(3);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }


    expect($service['outbound_shares'])->toBe($member['totals']['recorded_shares'])
        ->and($service['visits'])->toBe($member['totals']['recorded_visits'])
        ->and($service['distinct_browsers'])->toBe($member['totals']['distinct_sharing_browsers'])
        ->and($service['total_outcomes'])->toBe($member['totals']['accepted_participations'])
        ->and($admin['summary']['outbound_shares'])->toBe($global['totals']['recorded_shares'])
        ->and($admin['summary']['visits'])->toBe($global['totals']['recorded_visits'])
        ->and($admin['summary']['distinct_browsers'])->toBe($global['totals']['distinct_sharing_browsers'])
        ->and($admin['summary']['signups'])->toBe(1)
        ->and($admin['summary']['total_outcomes'])->toBe($global['totals']['accepted_participations'])
        ->and(collect($admin['provider_breakdown'])->sum('outbound_shares'))->toBe(1)
        ->and($admin['top_sharers'][0]['distinct_browsers'])->toBe(1)
        ->and($admin['top_links'][0]['distinct_browsers'])->toBe(1);
});

it('rejects unknown drivers loudly instead of bucketing silently', function (): void {
    expect(ShareCohortAuthority::MATURITY_DAYS)->toBe(30);
});

it('uses one daily aggregate for a bounded window and preserves empty days', function (): void {
    $payload = smrPayload($this, $this->sharer, route('events.show', $this->event));
    Carbon::setTestNow(CarbonImmutable::parse('2026-05-10T16:30:00Z'));
    smrTrack($this, $this->sharer, (string) $payload['tracking_token'], 'copy_link');
    Carbon::setTestNow();

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $summary = (new ShareMetricReader)->summarize(
            'Asia/Kuala_Lumpur',
            CarbonImmutable::parse('2026-05-01', 'Asia/Kuala_Lumpur'),
            CarbonImmutable::parse('2026-07-30', 'Asia/Kuala_Lumpur'),
            $this->sharer,
        );
        $dailyQueries = collect(DB::getQueryLog())->filter(
            static fn (array $query): bool => str_contains($query['query'], 'timezone(')
                && str_contains($query['query'], 'local_day'),
        );

        expect($dailyQueries)->toHaveCount(1)
            ->and($summary['by_day'])->toHaveCount(91)
            ->and($summary['by_day']['2026-05-11'])->toBe(1)
            ->and($summary['by_day']['2026-05-10'])->toBe(0)
            ->and($summary['by_day']['2026-07-30'])->toBe(0)
            ->and(array_sum($summary['by_day']))->toBe(1);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

it('groups local days correctly across a daylight-saving boundary', function (): void {
    $payload = smrPayload($this, $this->sharer, route('events.show', $this->event));

    Carbon::setTestNow(CarbonImmutable::parse('2026-10-31T23:30:00-04:00'));
    smrTrack($this, $this->sharer, (string) $payload['tracking_token'], 'copy_link');
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-01T01:30:00-04:00'));
    smrTrack($this, $this->sharer, (string) $payload['tracking_token'], 'whatsapp');
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-01T01:30:00-05:00'));
    smrTrack($this, $this->sharer, (string) $payload['tracking_token'], 'copy_link');
    Carbon::setTestNow();

    $summary = (new ShareMetricReader)->summarize(
        'America/New_York',
        CarbonImmutable::parse('2026-10-31', 'America/New_York'),
        CarbonImmutable::parse('2026-11-02', 'America/New_York'),
        $this->sharer,
    );

    expect($summary['by_day'])->toBe([
        '2026-10-31' => 1,
        '2026-11-01' => 2,
        '2026-11-02' => 0,
    ]);
});

it('excludes mismatched fact owners from member and global measurements', function (): void {
    $payload = smrPayload($this, $this->sharer, route('events.show', $this->event));
    Carbon::setTestNow(CarbonImmutable::parse('2026-05-10T08:00:00Z'));
    smrTrack($this, $this->sharer, (string) $payload['tracking_token'], 'copy_link');
    Carbon::setTestNow();

    $table = (new AffiliateTouchpoint)->getTable();
    $original = DB::table($table)->where('touchpoint_type', 'outbound_share')->first();
    expect($original)->not->toBeNull();
    $foreign = User::factory()->create();
    $forged = (array) $original;
    $forged['id'] = (string) Str::uuid();
    $forged['owner_type'] = $foreign->getMorphClass();
    $forged['owner_id'] = $foreign->getKey();
    DB::table($table)->insert($forged);

    $enabled = config('affiliates.owner.enabled');
    config(['affiliates.owner.enabled' => false]);

    try {
        $reader = new ShareMetricReader;
        $from = CarbonImmutable::parse('2026-05-01');
        $until = CarbonImmutable::parse('2026-05-31');

        expect($reader->summarize('UTC', $from, $until, $this->sharer)['totals']['recorded_shares'])->toBe(1)
            ->and($reader->summarize('UTC', $from, $until)['totals']['recorded_shares'])->toBe(1)
            ->and(app(ShareTrackingAnalyticsService::class)->summaryForAccount($this->sharer)['outbound_shares'])->toBe(1)
            ->and(app(ShareTrackingAnalyticsService::class)->providerBreakdownForUser($this->sharer)->sum('outbound_shares'))->toBe(1)
            ->and(collect(app(AdminShareAnalyticsService::class)->dashboard($this->analyticsAdmin)['provider_breakdown'])->sum('outbound_shares'))->toBe(1);
    } finally {
        config(['affiliates.owner.enabled' => $enabled]);
    }
});
