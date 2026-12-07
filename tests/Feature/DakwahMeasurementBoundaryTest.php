<?php

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use App\Features\ShareTracking\Queries\ShareMetricReader;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Services\ShareTrackingAnalyticsService;
use App\Features\ShareTracking\Support\ShareTrackingMeasurement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

test('invalid reporting starts withhold measurements consistently across readers', function (mixed $reportingStart): void {
    config(['share-tracking.reporting.reporting_start' => $reportingStart]);
    $user = User::factory()->create();
    app(AffiliatesShareTrackingService::class)->attributedUrl($user, route('events.index'), 'Events');
    $analytics = app(ShareTrackingAnalyticsService::class);

    $canonical = app(ShareMetricReader::class)->summarize(
        'UTC',
        CarbonImmutable::parse('2026-11-01'),
        CarbonImmutable::parse('2026-11-05'),
        $user,
    );

    expect(ShareTrackingMeasurement::reportingStart())->toBeNull()
        ->and(ShareTrackingMeasurement::status())->toBe('not_configured')
        ->and($canonical['status'])->toBe('not_configured')
        ->and($analytics->summaryForAccount($user)['visits'])->toBe(0)
        ->and($analytics->providerBreakdownForUser($user))->toBeEmpty()
        ->and($analytics->linksForUser($user)->first()->lastSharedAt)->toBeNull();
})->with([
    'missing' => null,
    'empty' => '',
    'whitespace' => '   ',
    'wrong type' => 360,
    'unparseable' => 'this-is-not-a-reporting-start',
    'invalid calendar date' => '2026-02-30',
    'relative' => 'tomorrow',
]);

test('absolute reporting starts retain their declared representation', function (string $reportingStart, string $expected): void {
    config(['share-tracking.reporting.reporting_start' => $reportingStart]);

    expect(ShareTrackingMeasurement::reportingStart())->toBe($expected)
        ->and(ShareTrackingMeasurement::status())->toBe('active');
})->with([
    'date' => ['2026-10-01', '2026-10-01'],
    'trimmed' => [' 2026-10-01 ', '2026-10-01'],
    'UTC instant' => ['2026-10-01T12:30:00Z', '2026-10-01T12:30:00Z'],
    'offset instant' => ['2026-10-01T12:30:00+08:00', '2026-10-01T12:30:00+08:00'],
]);

test('landing browser history remains visible in channel breakdowns without visit touchpoints', function (): void {
    config(['share-tracking.reporting.reporting_start' => '2026-10-01']);
    $this->travelTo(CarbonImmutable::parse('2026-11-05T12:00:00Z'));
    $user = User::factory()->create();
    app(AffiliatesShareTrackingService::class)->attributedUrl($user, route('events.index'), 'Events');
    $link = AffiliateLink::query()->firstOrFail();

    AffiliateAttribution::query()->forceCreate([
        'owner_type' => Affiliate::query()->whereKey($link->affiliate_id)->firstOrFail()->owner_type,
        'owner_id' => Affiliate::query()->whereKey($link->affiliate_id)->firstOrFail()->owner_id,
        'affiliate_id' => $link->affiliate_id,
        'affiliate_code' => Affiliate::query()->whereKey($link->affiliate_id)->value('code'),
        'affiliate_link_id' => $link->id,
        'subject_key' => $link->subject_key,
        'subject_instance' => 'default',
        'attribution_type' => 'landing',
        'cookie_value' => 'historical-landing-channel',
        'landing_url' => $link->destination_url,
        'visitor_key' => 'historical-browser',
        'channel' => 'telegram',
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);
    $analytics = app(ShareTrackingAnalyticsService::class);
    $linkData = $analytics->findLinkForUser($user, $link->id);
    $expected = [
        'provider' => 'telegram',
        'label' => 'Telegram',
        'outbound_shares' => 0,
        'visits' => 0,
        'distinct_browsers' => 1,
        'outcomes' => 0,
        'signups' => 0,
        'event_registrations' => 0,
        'event_checkins' => 0,
        'event_submissions' => 0,
    ];

    expect($analytics->summaryForAccount($user)['distinct_browsers'])->toBe(1)
        ->and($analytics->providerBreakdownForUser($user)->firstWhere('provider', 'telegram'))->toBe($expected)
        ->and($analytics->providerBreakdownForLink($user, $linkData)->firstWhere('provider', 'telegram'))->toBe($expected);
});

function dakwahBoundaryFacts(AffiliateLink $linkedPage, AffiliateLink $factOwner, CarbonInterface $at): AffiliateAttribution
{
    $reference = (string) Str::uuid();
    $attribution = AffiliateAttribution::query()->forceCreate([
        'owner_type' => Affiliate::query()->whereKey($factOwner->affiliate_id)->firstOrFail()->owner_type,
        'owner_id' => Affiliate::query()->whereKey($factOwner->affiliate_id)->firstOrFail()->owner_id,
        'affiliate_id' => $factOwner->affiliate_id,
        'affiliate_code' => Affiliate::query()->whereKey($factOwner->affiliate_id)->value('code'),
        'affiliate_link_id' => $linkedPage->id,
        'subject_key' => $linkedPage->subject_key,
        'subject_instance' => 'default',
        'attribution_type' => 'landing',
        'cookie_value' => $reference,
        'landing_url' => $linkedPage->destination_url,
        'visitor_key' => $reference,
        'channel' => 'telegram',
        'first_seen_at' => $at,
        'last_seen_at' => $at,
    ]);

    foreach (['outbound_share', 'visit'] as $type) {
        AffiliateTouchpoint::query()->forceCreate([
            'owner_type' => Affiliate::query()->whereKey($factOwner->affiliate_id)->firstOrFail()->owner_type,
            'owner_id' => Affiliate::query()->whereKey($factOwner->affiliate_id)->firstOrFail()->owner_id,
            'affiliate_id' => $factOwner->affiliate_id,
            'affiliate_code' => $attribution->affiliate_code,
            'affiliate_attribution_id' => $attribution->id,
            'affiliate_link_id' => $linkedPage->id,
            'touchpoint_type' => $type,
            'visitor_key' => $reference,
            'channel' => 'telegram',
            'touched_at' => $at,
        ]);
    }

    AffiliateConversion::query()->forceCreate([
        'owner_type' => Affiliate::query()->whereKey($factOwner->affiliate_id)->firstOrFail()->owner_type,
        'owner_id' => Affiliate::query()->whereKey($factOwner->affiliate_id)->firstOrFail()->owner_id,
        'affiliate_id' => $factOwner->affiliate_id,
        'affiliate_code' => $attribution->affiliate_code,
        'affiliate_attribution_id' => $attribution->id,
        'affiliate_link_id' => $linkedPage->id,
        'conversion_type' => 'signup',
        'external_reference' => $reference,
        'value_minor' => 0,
        'subtotal_minor' => 0,
        'commission_minor' => 0,
        'commission_currency' => 'MYR',
        'status' => ApprovedConversion::class,
        'channel' => 'telegram',
        'occurred_at' => $at,
    ]);

    return $attribution;
}

test('future facts are excluded from user and link measurements even later on the same day', function (int $futureHours): void {
    config(['share-tracking.reporting.reporting_start' => '2026-10-01']);
    $this->travelTo(CarbonImmutable::parse('2026-11-05T12:00:00Z'));
    $user = User::factory()->create();
    app(AffiliatesShareTrackingService::class)->attributedUrl($user, route('events.index'), 'Events');
    $link = AffiliateLink::query()->firstOrFail();
    dakwahBoundaryFacts($link, $link, now()->subMinute());
    dakwahBoundaryFacts($link, $link, now()->addHours($futureHours));
    $analytics = app(ShareTrackingAnalyticsService::class);
    $linkData = $analytics->findLinkForUser($user, $link->id);

    expect($analytics->summaryForAccount($user))->toBe([
        'outbound_shares' => 1,
        'visits' => 1,
        'distinct_browsers' => 1,
        'signups' => 1,
        'event_registrations' => 0,
        'event_checkins' => 0,
        'event_submissions' => 0,
        'total_outcomes' => 1,
    ])
        ->and($analytics->summaryForLink($user, $linkData))->toMatchArray([
            'outbound_shares' => 1,
            'visits' => 1,
            'distinct_browsers' => 1,
            'signups' => 1,
            'outcomes' => 1,
        ])
        ->and($analytics->linksForUser($user)->first()->visitsCount)->toBe(1)
        ->and($analytics->providerBreakdownForUser($user)->sum('visits'))->toBe(1)
        ->and($analytics->providerBreakdownForLink($user, $linkData)->sum('visits'))->toBe(1)
        ->and($analytics->dailyPerformanceForLink($user, $linkData, 14, 'UTC')->sum('visits'))->toBe(1)
        ->and($analytics->dailyPerformanceForLink($user, $linkData, 14, 'UTC')->sum('outcomes'))->toBe(1)
        ->and($analytics->outcomeBreakdownForLink($user, $linkData)->sum('count'))->toBe(1)
        ->and($analytics->recentVisitsForLink($user, $linkData))->toHaveCount(1)
        ->and($analytics->recentOutcomesForLink($user, $linkData))->toHaveCount(1)
        ->and($analytics->recentOutcomesForUser($user))->toHaveCount(1)
        ->and($analytics->activityWindowForLink($user, $linkData)['last_visit_at']->equalTo(now()->subMinute()))->toBeTrue();
})->with([
    'later today' => 1,
    'tomorrow' => 24,
]);

test('link detail excludes foreign affiliate facts incorrectly pointing at an owned link', function (): void {
    config(['share-tracking.reporting.reporting_start' => '2026-10-01']);
    $this->travelTo(CarbonImmutable::parse('2026-11-05T12:00:00Z'));
    $user = User::factory()->create();
    $other = User::factory()->create();
    $shares = app(AffiliatesShareTrackingService::class);
    $shares->attributedUrl($user, route('events.index'), 'Events');
    $link = AffiliateLink::query()->firstOrFail();
    $shares->attributedUrl($other, route('events.index'), 'Events');
    $foreignLink = AffiliateLink::query()->where('id', '!=', $link->id)->firstOrFail();
    dakwahBoundaryFacts($link, $foreignLink, now()->subMinute());
    $analytics = app(ShareTrackingAnalyticsService::class);
    $linkData = $analytics->findLinkForUser($user, $link->id);

    expect($analytics->summaryForAccount($user)['total_outcomes'])->toBe(0)
        ->and($analytics->summaryForLink($user, $linkData))->toBe([
            'outbound_shares' => 0,
            'visits' => 0,
            'distinct_browsers' => 0,
            'outcomes' => 0,
            'signups' => 0,
            'event_registrations' => 0,
            'event_checkins' => 0,
            'event_submissions' => 0,
        ])
        ->and($analytics->providerBreakdownForLink($user, $linkData))->toBeEmpty()
        ->and($analytics->dailyPerformanceForLink($user, $linkData, 14, 'UTC')->sum('visits'))->toBe(0)
        ->and($analytics->dailyPerformanceForLink($user, $linkData, 14, 'UTC')->sum('outcomes'))->toBe(0)
        ->and($analytics->outcomeBreakdownForLink($user, $linkData))->toBeEmpty()
        ->and($analytics->recentVisitsForLink($user, $linkData))->toBeEmpty()
        ->and($analytics->recentOutcomesForLink($user, $linkData))->toBeEmpty()
        ->and($analytics->activityWindowForLink($user, $linkData)['latest_activity_at'])->toBeNull();
});

test('deactivated links keep their historical detail report readable without creating a replacement link', function (): void {
    config(['share-tracking.reporting.reporting_start' => '2026-10-01']);
    $this->travelTo(CarbonImmutable::parse('2026-11-05T12:00:00Z'));
    $user = User::factory()->create();
    app(AffiliatesShareTrackingService::class)->attributedUrl($user, route('events.index'), 'Historical events');
    $link = AffiliateLink::query()->firstOrFail();
    dakwahBoundaryFacts($link, $link, now()->subMinute());
    $link->update(['deactivated_at' => now()]);
    $analytics = app(ShareTrackingAnalyticsService::class);

    $this->actingAs($user)->get(route('dakwah.links.show', ['link' => $link->id]))
        ->assertSuccessful()
        ->assertSee('Historical events');

    expect(AffiliateLink::query()->count())->toBe(1)
        ->and($analytics->summaryForAccount($user)['visits'])->toBe(1)
        ->and($analytics->summaryForLink($user, $analytics->findLinkForUser($user, $link->id))['signups'])->toBe(1);
});

test('link detail reuses a single authorized scope without leaking across users', function (): void {
    config(['share-tracking.reporting.reporting_start' => '2026-10-01']);
    $this->travelTo(CarbonImmutable::parse('2026-11-05T12:00:00Z'));
    $user = User::factory()->create();
    $other = User::factory()->create();
    app(AffiliatesShareTrackingService::class)->attributedUrl($user, route('events.index'), 'Events');
    $link = AffiliateLink::query()->firstOrFail();
    dakwahBoundaryFacts($link, $link, now()->subMinute());
    $analytics = app(ShareTrackingAnalyticsService::class);
    $data = $analytics->findLinkForUser($user, $link->id);
    $connection = (new AffiliateLink)->getConnection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        $expected = [
            $analytics->summaryForLink($user, $data),
            $analytics->providerBreakdownForLink($user, $data),
            $analytics->dailyPerformanceForLink($user, $data, 14, 'UTC'),
            $analytics->outcomeBreakdownForLink($user, $data),
            $analytics->recentVisitsForLink($user, $data),
            $analytics->recentOutcomesForLink($user, $data),
            $analytics->activityWindowForLink($user, $data),
        ];
        $separateQueries = count($connection->getQueryLog());
        $connection->flushQueryLog();

        $report = $analytics->linkDetailReport($user, $data, 14, 'UTC');
        $reportQueries = count($connection->getQueryLog());
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    expect([
        $report->summary,
        $report->providerBreakdown,
        $report->dailyPerformance,
        $report->outcomeBreakdown,
        $report->recentVisits,
        $report->recentOutcomes,
        $report->activityWindow,
    ])->toEqual($expected)
        ->and($reportQueries)->toBeLessThanOrEqual($separateQueries - 12)
        ->and(fn () => $analytics->linkDetailReport($other, $data, 14, 'UTC'))
        ->toThrow(NotFoundHttpException::class)
        ->and(fn () => $analytics->linkDetailReport($user, $data, 14, 'not-a-timezone'))
        ->toThrow(InvalidArgumentException::class);
});
