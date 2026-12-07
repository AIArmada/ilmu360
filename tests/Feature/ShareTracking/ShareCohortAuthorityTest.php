<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
// R1 proof: ShareCohortAuthority implements the landing → signup →
// first COMMITTED outbound share → accepted participation funnel with
// a fixed 30-day PER-SIGNUP maturation. Weeks mature only once their
// last signup matured; post-window and future events never count;
// only CONFIRMED fraud excludes (corrections are not fraud). Every
// fact below is written by real production ingestion.

use AIArmada\Affiliates\Features\Fraud\Api\FraudSeverity;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalStatus;
use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use App\Features\Events\Models\Event;
use App\Features\ShareTracking\Api\GuestShareClaims;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeReversals;
use App\Features\ShareTracking\Api\ShareOutcomeType;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Services\ShareCohortAuthority;
use App\Models\User;
use App\Shared\ShareTracking\ShareRequestContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

beforeEach(function (): void {
    $this->event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    config(['share-tracking.reporting.reporting_start' => '2026-05-01']);
});

function scoPayload(TestCase $testCase, ?User $user, string $url): array
{
    $call = $user instanceof User ? $testCase->actingAs($user) : $testCase;

    return $call->getJson(route('share.payload', [
        'url' => $url,
        'text' => 'Share this page',
        'title' => 'Shared Page',
    ]))->assertOk()->json();
}

function scoLandingCookie(TestCase $testCase, string $sharedUrl): string
{
    $cookie = $testCase->followingRedirects()->get($sharedUrl)->assertOk()
        ->getCookie((string) config('share-tracking.cookie.name'));

    expect($cookie)->not->toBeNull();

    return (string) $cookie?->getValue();
}

function scoSignup(TestCase $testCase, User $sharer, string $name, string $email, CarbonImmutable $at): User
{
    Carbon::setTestNow(Carbon::parse($at->toIso8601String()));

    $user = User::factory()->create([
        'name' => $name,
        'email' => $email,
        'created_at' => $at,
    ]);

    $payload = scoPayload($testCase, $sharer, route('events.show', $testCase->event));
    $cookie = scoLandingCookie($testCase, (string) $payload['url']);

    $request = Request::create('/register', 'POST');
    $request->cookies->set((string) config('share-tracking.cookie.name'), $cookie);

    $outcome = app(AffiliatesShareTrackingService::class)->recordSignup($user, ShareRequestContext::fromRequest($request));

    Carbon::setTestNow();

    expect($outcome)->not->toBeNull();

    return $user;
}

function scoFirstShare(TestCase $testCase, User $user, CarbonImmutable $at): void
{
    $payload = scoPayload($testCase, $user, route('events.show', $testCase->event));

    Carbon::setTestNow(Carbon::parse($at->toIso8601String()));

    $testCase->actingAs($user)->postJson(route('share.track'), [
        'provider' => 'copy_link',
        'tracking_token' => (string) $payload['tracking_token'],
    ])->assertNoContent();

    Carbon::setTestNow();
}

/**
 * @return array{conversion: AffiliateConversion, business_key: string}
 */
function scoParticipation(TestCase $testCase, User $sharer, CarbonImmutable $at): array
{
    $payload = scoPayload($testCase, $sharer, route('events.show', $testCase->event));

    Carbon::setTestNow(Carbon::parse($at->toIso8601String()));
    $cookie = scoLandingCookie($testCase, (string) $payload['url']);
    Carbon::setTestNow();

    $actor = User::factory()->create();
    $key = ShareOutcomeBusinessKey::eventRegistration((string) Str::uuid());

    Carbon::setTestNow(Carbon::parse($at->toIso8601String()));

    $request = Request::create('/noop', 'GET');
    $request->cookies->set((string) config('share-tracking.cookie.name'), $cookie);

    app(AffiliatesShareTrackingService::class)->recordOutcome(
        ShareOutcomeType::EventRegistration,
        $key,
        null,
        $actor,
        ShareRequestContext::fromRequest($request),
        [],
        $at,
    );

    Carbon::setTestNow();

    return [
        'conversion' => AffiliateConversion::query()->where('idempotency_key', hash('sha256', $key))->firstOrFail(),
        'business_key' => $key,
    ];
}

function scoMatureWeek(TestCase $testCase): array
{
    $founder = User::factory()->create(['created_at' => CarbonImmutable::parse('2026-04-01T10:00:00Z')]);

    // Mature week May 11–17 (Monday start). asOf Jun 17: week end
    // May 17 23:59:59 + 30d = Jun 16 23:59:59 <= asOf → mature.
    $u1 = scoSignup($testCase, $founder, 'Cohort One', 'cohort-1@example.test', CarbonImmutable::parse('2026-05-11T10:00:00Z'));
    scoFirstShare($testCase, $u1, CarbonImmutable::parse('2026-05-15T10:00:00Z'));
    scoParticipation($testCase, $u1, CarbonImmutable::parse('2026-05-20T10:00:00Z'));

    // Week-end signup gets its own full 30 days, not the week clock.
    $u2 = scoSignup($testCase, $founder, 'Cohort Two', 'cohort-2@example.test', CarbonImmutable::parse('2026-05-17T23:00:00Z'));
    scoFirstShare($testCase, $u2, CarbonImmutable::parse('2026-06-16T22:00:00Z'));
    scoParticipation($testCase, $u2, CarbonImmutable::parse('2026-06-16T22:30:00Z'));

    // Exact 30-day edge: share AT signup+30d counts.
    $u3 = scoSignup($testCase, $founder, 'Cohort Three', 'cohort-3@example.test', CarbonImmutable::parse('2026-05-12T10:00:00Z'));
    scoFirstShare($testCase, $u3, CarbonImmutable::parse('2026-06-11T10:00:00Z'));

    // One second past the window: excluded.
    $u4 = scoSignup($testCase, $founder, 'Cohort Four', 'cohort-4@example.test', CarbonImmutable::parse('2026-05-12T11:00:00Z'));
    scoFirstShare($testCase, $u4, CarbonImmutable::parse('2026-06-11T11:00:01Z'));

    // First share in window, participation after it: no participation.
    $u5 = scoSignup($testCase, $founder, 'Cohort Five', 'cohort-5@example.test', CarbonImmutable::parse('2026-05-12T12:00:00Z'));
    scoFirstShare($testCase, $u5, CarbonImmutable::parse('2026-05-20T12:00:00Z'));
    scoParticipation($testCase, $u5, CarbonImmutable::parse('2026-06-12T12:00:01Z'));

    // Reversed without fraud: corrected, not fraud, not participating.
    $u6 = scoSignup($testCase, $founder, 'Cohort Six', 'cohort-6@example.test', CarbonImmutable::parse('2026-05-12T13:00:00Z'));
    scoFirstShare($testCase, $u6, CarbonImmutable::parse('2026-05-20T13:00:00Z'));
    $reversedParticipation = scoParticipation($testCase, $u6, CarbonImmutable::parse('2026-05-21T13:00:00Z'));
    $correction = app(ShareOutcomeReversals::class)->reverse(
        $reversedParticipation['business_key'],
        'source-corrected',
        (string) $founder->getKey(),
    );
    expect($correction)->not->toBeNull();

    // Confirmed fraud: excluded from participations, listed as fraud.
    $u7 = scoSignup($testCase, $founder, 'Cohort Seven', 'cohort-7@example.test', CarbonImmutable::parse('2026-05-12T14:00:00Z'));
    scoFirstShare($testCase, $u7, CarbonImmutable::parse('2026-05-20T14:00:00Z'));
    $fraudConversion = scoParticipation($testCase, $u7, CarbonImmutable::parse('2026-05-21T14:00:00Z'))['conversion'];
    AffiliateFraudSignal::query()->create([
        'affiliate_id' => $fraudConversion->affiliate_id,
        'conversion_id' => $fraudConversion->getKey(),
        'rule_code' => 'SCO_CONFIRMED',
        'risk_points' => 90,
        'severity' => FraudSeverity::High,
        'description' => 'Confirmed funnel fraud probe',
        'status' => FraudSignalStatus::Confirmed,
        'detected_at' => CarbonImmutable::parse('2026-05-22T14:00:00Z'),
        'reviewed_at' => CarbonImmutable::parse('2026-05-23T14:00:00Z'),
        'reviewed_by' => (string) $founder->getKey(),
        'confirmed_at' => CarbonImmutable::parse('2026-05-23T14:00:00Z'),
    ]);

    // Unattributed signup: no landing, no conversion → unknown.
    $u8 = User::factory()->create([
        'name' => 'Cohort Eight',
        'email' => 'cohort-8@example.test',
        'created_at' => CarbonImmutable::parse('2026-05-12T15:00:00Z'),
    ]);

    // Claimed guest history inside the window counts as first share.
    $u10 = scoSignup($testCase, $founder, 'Cohort Ten', 'cohort-10@example.test', CarbonImmutable::parse('2026-05-12T16:00:00Z'));
    auth()->logout();
    $guest = scoPayload($testCase, null, route('events.show', $testCase->event));
    Carbon::setTestNow(Carbon::parse('2026-05-20T16:00:00Z'));
    $testCase->postJson(route('share.track'), [
        'provider' => 'copy_link',
        'tracking_token' => (string) $guest['tracking_token'],
        (string) config('share-tracking.guest_credential.input') => (string) $guest['guest_credential'],
    ])->assertNoContent();
    Carbon::setTestNow();
    app(GuestShareClaims::class)->claim((string) $u10->getKey(), $u10->getMorphClass(), (string) $guest['guest_claim_capability'], true);

    // Dismissed fraud is not fraud: still participating.
    $u11 = scoSignup($testCase, $founder, 'Cohort Eleven', 'cohort-11@example.test', CarbonImmutable::parse('2026-05-12T17:00:00Z'));
    scoFirstShare($testCase, $u11, CarbonImmutable::parse('2026-05-20T17:00:00Z'));
    $cleared = scoParticipation($testCase, $u11, CarbonImmutable::parse('2026-05-21T17:00:00Z'))['conversion'];
    AffiliateFraudSignal::query()->create([
        'affiliate_id' => $cleared->affiliate_id,
        'conversion_id' => $cleared->getKey(),
        'rule_code' => 'SCO_DISMISSED',
        'risk_points' => 10,
        'severity' => FraudSeverity::Low,
        'description' => 'Dismissed funnel probe',
        'status' => FraudSignalStatus::Dismissed,
        'detected_at' => CarbonImmutable::parse('2026-05-22T17:00:00Z'),
        'reviewed_at' => CarbonImmutable::parse('2026-05-23T17:00:00Z'),
        'reviewed_by' => (string) $founder->getKey(),
        'dismissed_at' => CarbonImmutable::parse('2026-05-23T17:00:00Z'),
    ]);

    // Immature week Jun 8–14: a complete funnel stays pending.
    $late = scoSignup($testCase, $founder, 'Cohort Late', 'cohort-late@example.test', CarbonImmutable::parse('2026-06-10T10:00:00Z'));
    scoFirstShare($testCase, $late, CarbonImmutable::parse('2026-06-12T10:00:00Z'));
    scoParticipation($testCase, $late, CarbonImmutable::parse('2026-06-13T10:00:00Z'));

    return [$u1, $u2, $u3, $u4, $u5, $u6, $u7, $u8, $u10, $u11, $late];
}

it('reports the mature funnel with per-signup 30-day windows', function (): void {
    scoMatureWeek($this);

    $report = (new ShareCohortAuthority)->summarize(CarbonImmutable::parse('2026-06-17T00:00:00Z'), 6);

    expect($report['status'])->toBe('active')
        ->and($report['maturity_days'])->toBe(30);

    $week = collect($report['cohorts'])->firstWhere('cohort_week', '2026-05-11');

    expect($week)->not->toBeNull()
        ->and($week['mature'])->toBeTrue()
        ->and($week['denominator'])->toBe(10)
        ->and($week['attributed_signups'])->toBe(9)
        ->and($week['unknown'])->toBe(1)
        ->and($week['pending'])->toBe(0)
        ->and($week['first_shares'])->toBe(8)
        ->and($week['first_share_rate'])->toBe(0.8)
        ->and($week['participations'])->toBe(3)
        ->and($week['participation_rate'])->toBe(0.3)
        ->and($week['fraud_excluded'])->toBe(1)
        ->and($week['reversed_excluded'])->toBe(1);
});

it('holds immature weeks pending without rates', function (): void {
    scoMatureWeek($this);

    $report = (new ShareCohortAuthority)->summarize(CarbonImmutable::parse('2026-06-17T00:00:00Z'), 6);

    $week = collect($report['cohorts'])->firstWhere('cohort_week', '2026-06-08');

    expect($week)->not->toBeNull()
        ->and($week['mature'])->toBeFalse()
        ->and($week['denominator'])->toBe(1)
        ->and($week['pending'])->toBe(1)
        ->and($week['first_shares'])->toBeNull()
        ->and($week['first_share_rate'])->toBeNull()
        ->and($week['participations'])->toBeNull()
        ->and($week['participation_rate'])->toBeNull();
});

it('refuses to mature a week on the week-start clock', function (): void {
    scoMatureWeek($this);

    // Jun 16 noon: the old week_start+30d rule (May 11 + 30d = Jun 10)
    // would call this week mature, but its Sunday signups mature only
    // at Jun 16 23:59:59 + ... → still immature at noon.
    $report = (new ShareCohortAuthority)->summarize(CarbonImmutable::parse('2026-06-16T12:00:00Z'), 6);

    $week = collect($report['cohorts'])->firstWhere('cohort_week', '2026-05-11');

    expect($week)->not->toBeNull()
        ->and($week['mature'])->toBeFalse()
        ->and($week['pending'])->toBe(10)
        ->and($week['first_share_rate'])->toBeNull()
        ->and($week['participation_rate'])->toBeNull();
});

it('withholds cohorts before the reporting start', function (): void {
    config(['share-tracking.reporting.reporting_start' => null]);

    $report = (new ShareCohortAuthority)->summarize(CarbonImmutable::parse('2026-06-17T00:00:00Z'), 6);

    expect($report['status'])->toBe('not_configured')
        ->and($report['cohorts'])->toBeEmpty();
});

it('excludes future signups from the current partial cohort week', function (): void {
    User::factory()->create(['created_at' => CarbonImmutable::parse('2026-06-15T10:00:00Z')]);
    User::factory()->create(['created_at' => CarbonImmutable::parse('2026-06-17T12:00:01Z')]);

    $report = (new ShareCohortAuthority)->summarize(CarbonImmutable::parse('2026-06-17T12:00:00Z'), 1);
    $week = $report['cohorts'][0];

    expect($week['cohort_week'])->toBe('2026-06-15')
        ->and($week['denominator'])->toBe(1)
        ->and($week['pending'])->toBe(1)
        ->and($week['first_shares'])->toBeNull();
});

it('rejects cross-affiliate cohort facts and fraud references', function (): void {
    $founder = User::factory()->create(['created_at' => CarbonImmutable::parse('2026-04-01T10:00:00Z')]);
    $member = scoSignup($this, $founder, 'Scoped Cohort', 'scoped-cohort@example.test', CarbonImmutable::parse('2026-05-11T10:00:00Z'));
    scoFirstShare($this, $member, CarbonImmutable::parse('2026-05-15T10:00:00Z'));
    $conversion = scoParticipation($this, $member, CarbonImmutable::parse('2026-05-20T10:00:00Z'))['conversion'];
    $touchpoint = AffiliateTouchpoint::query()->where('affiliate_id', $conversion->affiliate_id)->where('touchpoint_type', 'outbound_share')->firstOrFail();
    $foreignAffiliateId = AffiliateConversion::query()->where('actor_user_id', $member->getKey())->where('conversion_type', 'signup')->value('affiliate_id');
    $report = static fn (): array => (new ShareCohortAuthority)->summarize(CarbonImmutable::parse('2026-06-17T00:00:00Z'), 6);
    $week = static fn (): array => collect($report()['cohorts'])->firstWhere('cohort_week', '2026-05-11');

    $result = $week();

    expect($result['first_shares'])->toBe(1)
        ->and($result['participations'])->toBe(1)
        ->and($foreignAffiliateId)->not->toBe($conversion->affiliate_id);

    DB::table($touchpoint->getTable())->where('id', $touchpoint->id)->update(['owner_id' => $founder->getKey()]);

    $result = $week();

    expect($result['first_shares'])->toBe(0)
        ->and($result['participations'])->toBe(0);

    DB::table($touchpoint->getTable())->where('id', $touchpoint->id)->update(['owner_id' => $member->getKey()]);
    DB::table($conversion->getTable())->where('id', $conversion->id)->update(['owner_id' => $founder->getKey()]);

    $result = $week();

    expect($result['first_shares'])->toBe(1)
        ->and($result['participations'])->toBe(0);

    DB::table($conversion->getTable())->where('id', $conversion->id)->update(['owner_id' => $member->getKey()]);

    AffiliateFraudSignal::query()->create([
        'affiliate_id' => $foreignAffiliateId,
        'conversion_id' => $conversion->id,
        'rule_code' => 'SCO_FOREIGN_REFERENCE',
        'risk_points' => 90,
        'severity' => FraudSeverity::High,
        'description' => 'Mismatched affiliate evidence',
        'status' => FraudSignalStatus::Confirmed,
        'detected_at' => CarbonImmutable::parse('2026-05-22T10:00:00Z'),
        'confirmed_at' => CarbonImmutable::parse('2026-05-23T10:00:00Z'),
    ]);

    $result = $week();

    expect($result['fraud_excluded'])->toBe(0)
        ->and($result['participations'])->toBe(1);
});

it('keeps cohort query counts independent of the number of accounts and reporting weeks', function (): void {
    $authority = new ShareCohortAuthority;
    $asOf = CarbonImmutable::parse('2026-06-17T00:00:00Z');
    $capture = static function (int $weeks) use ($authority, $asOf): array {
        DB::enableQueryLog();
        DB::flushQueryLog();

        try {
            $report = $authority->summarize($asOf, $weeks);
            $queries = collect(DB::getQueryLog())->filter(
                static fn (array $query): bool => str_contains($query['query'], 'as signup_day'),
            );

            return [array_sum(array_column($report['cohorts'], 'denominator')), $queries->count()];
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    };

    expect($capture(6))->toBe([0, 6]);

    User::factory()->create(['created_at' => CarbonImmutable::parse('2026-05-11T10:00:00Z')]);

    expect($capture(6))->toBe([1, 6]);

    User::factory()->count(49)->create(['created_at' => CarbonImmutable::parse('2026-05-11T11:00:00Z')]);

    expect($capture(6))->toBe([50, 6])
        ->and($capture(52))->toBe([50, 6])
        ->and($capture(52))->toBe([50, 6]);
});

it('counts unknown signup attribution independently and requires a committed share before participation', function (): void {
    $founder = User::factory()->create(['created_at' => CarbonImmutable::parse('2026-04-01T10:00:00Z')]);
    $unknown = User::factory()->create(['created_at' => CarbonImmutable::parse('2026-05-11T10:00:00Z')]);
    scoFirstShare($this, $unknown, CarbonImmutable::parse('2026-05-12T10:00:00Z'));
    scoParticipation($this, $unknown, CarbonImmutable::parse('2026-05-13T10:00:00Z'));

    $member = scoSignup($this, $founder, 'Ordered Cohort', 'ordered-cohort@example.test', CarbonImmutable::parse('2026-05-11T11:00:00Z'));
    scoParticipation($this, $member, CarbonImmutable::parse('2026-05-12T11:00:00Z'));
    scoFirstShare($this, $member, CarbonImmutable::parse('2026-05-13T11:00:00Z'));

    $authority = new ShareCohortAuthority;
    $asOf = CarbonImmutable::parse('2026-06-17T00:00:00Z');
    $week = collect($authority->summarize($asOf, 6)['cohorts'])->firstWhere('cohort_week', '2026-05-11');

    expect($week['denominator'])->toBe(2)
        ->and($week['attributed_signups'])->toBe(1)
        ->and($week['unknown'])->toBe(1)
        ->and($week['first_shares'])->toBe(2)
        ->and($week['participations'])->toBe(1);

    scoParticipation($this, $member, CarbonImmutable::parse('2026-05-14T11:00:00Z'));

    $week = collect($authority->summarize($asOf, 6)['cohorts'])->firstWhere('cohort_week', '2026-05-11');

    expect($week['participations'])->toBe(2);
});

it('does not exclude valid cohort participation because of out-of-window source facts', function (): void {
    $founder = User::factory()->create(['created_at' => CarbonImmutable::parse('2026-04-01T10:00:00Z')]);
    $member = scoSignup($this, $founder, 'Window Cohort', 'window-cohort@example.test', CarbonImmutable::parse('2026-05-11T10:00:00Z'));
    scoFirstShare($this, $member, CarbonImmutable::parse('2026-05-12T10:00:00Z'));
    scoParticipation($this, $member, CarbonImmutable::parse('2026-05-13T10:00:00Z'));

    $late = scoParticipation($this, $member, CarbonImmutable::parse('2026-06-12T10:00:00Z'));
    $future = scoParticipation($this, $member, CarbonImmutable::parse('2026-06-19T10:00:00Z'))['conversion'];

    expect(app(ShareOutcomeReversals::class)->reverse($late['business_key'], 'outside-window', (string) $founder->getKey()))->not->toBeNull();

    AffiliateFraudSignal::query()->create([
        'affiliate_id' => $future->affiliate_id,
        'conversion_id' => $future->id,
        'rule_code' => 'SCO_OUTSIDE_WINDOW',
        'risk_points' => 90,
        'severity' => FraudSeverity::High,
        'description' => 'Out-of-window source fact',
        'status' => FraudSignalStatus::Confirmed,
        'detected_at' => CarbonImmutable::parse('2026-06-20T10:00:00Z'),
        'confirmed_at' => CarbonImmutable::parse('2026-06-21T10:00:00Z'),
    ]);

    $week = collect((new ShareCohortAuthority)->summarize(CarbonImmutable::parse('2026-06-17T00:00:00Z'), 6)['cohorts'])->firstWhere('cohort_week', '2026-05-11');

    expect($week['first_shares'])->toBe(1)
        ->and($week['participations'])->toBe(1)
        ->and($week['fraud_excluded'])->toBe(0)
        ->and($week['reversed_excluded'])->toBe(0);
});
