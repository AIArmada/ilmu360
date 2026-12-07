<?php

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Services\ShareTrackingAnalyticsService;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    config(['share-tracking.reporting.reporting_start' => '2026-10-01']);
});

test('prepared links have no last share or recent activity until an outbound share is recorded', function (): void {
    $this->travelTo(now()->setDate(2026, 11, 5)->startOfDay());
    $user = User::factory()->create();
    app(AffiliatesShareTrackingService::class)->attributedUrl($user, route('events.index'), 'Events');
    $link = AffiliateLink::query()->firstOrFail();
    $analytics = app(ShareTrackingAnalyticsService::class);

    expect($analytics->findLinkForUser($user, $link->id)->lastSharedAt)->toBeNull()
        ->and($analytics->linksForUser($user, status: 'active'))->toBeEmpty();

    $this->actingAs($user)->get(route('share.redirect', [
        'provider' => 'whatsapp',
        'text' => 'Share Events',
        'url' => route('events.index'),
        'title' => 'Events',
    ]))->assertRedirect();
    $recorded = $analytics->findLinkForUser($user, $link->id)->lastSharedAt;
    $this->travel(1)->hours();
    $link->touch();

    expect($recorded)->not->toBeNull()
        ->and($analytics->findLinkForUser($user, $link->id)->lastSharedAt->equalTo($recorded))->toBeTrue()
        ->and($analytics->linksForUser($user, status: 'active'))->toHaveCount(1);
});

test('channel breakdown includes unattributed channels so visits reconcile with the total', function (): void {
    $user = User::factory()->create();
    app(AffiliatesShareTrackingService::class)->attributedUrl($user, route('events.index'), 'Events');
    $link = AffiliateLink::query()->firstOrFail();

    $attribution = AffiliateAttribution::query()->forceCreate([
        'owner_type' => Affiliate::query()->whereKey($link->affiliate_id)->firstOrFail()->owner_type,
        'owner_id' => Affiliate::query()->whereKey($link->affiliate_id)->firstOrFail()->owner_id,
        'affiliate_id' => $link->affiliate_id,
        'affiliate_code' => Affiliate::query()->whereKey($link->affiliate_id)->value('code'),
        'subject_key' => $link->id,
        'subject_instance' => 'share_tracking_link',
        'affiliate_link_id' => $link->id,
        'attribution_type' => 'landing',
        'cookie_value' => 'direct-channel-test',
        'landing_url' => $link->destination_url,
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);

    foreach ([null, '', 'whatsapp'] as $channel) {
        AffiliateTouchpoint::query()->forceCreate([
            'owner_type' => Affiliate::query()->whereKey($link->affiliate_id)->firstOrFail()->owner_type,
            'owner_id' => Affiliate::query()->whereKey($link->affiliate_id)->firstOrFail()->owner_id,
            'affiliate_id' => $link->affiliate_id,
            'affiliate_code' => $attribution->affiliate_code,
            'affiliate_attribution_id' => $attribution->id,
            'affiliate_link_id' => $link->id,
            'touchpoint_type' => 'visit',
            'channel' => $channel,
            'touched_at' => now(),
        ]);
    }

    $analytics = app(ShareTrackingAnalyticsService::class);
    $breakdown = $analytics->providerBreakdownForUser($user);

    expect($breakdown->firstWhere('provider', 'direct')['visits'])->toBe(2)
        ->and($breakdown->sum('visits'))->toBe(3)
        ->and($analytics->summaryForAccount($user)['visits'])->toBe(3);
});

test('loading a library uses bounded measurement queries as the number of links grows', function (): void {
    $user = User::factory()->create();
    $share = app(AffiliatesShareTrackingService::class);
    $share->attributedUrl($user, route('events.index'), 'Events');
    $analytics = app(ShareTrackingAnalyticsService::class);

    DB::enableQueryLog();
    DB::flushQueryLog();
    $analytics->linksForUser($user);
    $singleLinkQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    $share->attributedUrl($user, route('institutions.index'), 'Institutions');
    $share->attributedUrl($user, route('persons.index'), 'Speakers');

    DB::enableQueryLog();
    DB::flushQueryLog();
    $links = $analytics->linksForUser($user);
    $multipleLinkQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($links)->toHaveCount(3)
        ->and($multipleLinkQueries)->toBe($singleLinkQueries);
});

test('link pages and subject rankings are selected by PostgreSQL with stable ties and scoped totals', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $share = app(AffiliatesShareTrackingService::class);

    foreach (['events.index', 'institutions.index', 'persons.index'] as $route) {
        $share->attributedUrl($user, route($route), $route);
    }

    $share->attributedUrl($other, route('events.index'), 'Foreign');
    $analytics = app(ShareTrackingAnalyticsService::class);

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $page = $analytics->paginateLinksForUser($user, 'recent', null, 'all', 'all', 2, 2, 'page', '/dakwah');
        $queries = collect(DB::getQueryLog())->pluck('query');

        expect($page->total())->toBe(3)
            ->and($page->count())->toBe(1)
            ->and($queries->contains(fn (string $sql): bool => str_contains($sql, 'link_metrics') && str_contains($sql, 'limit 2 offset 2')))->toBeTrue();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $first = $analytics->paginateLinksForUser($user, 'recent', null, 'all', 'all', 1, 2, 'page', '/dakwah');
    $all = $analytics->linksForUser($user);

    expect($first->getCollection()->pluck('id')->concat($page->getCollection()->pluck('id'))->all())->toBe($all->pluck('id')->all())
        ->and($analytics->subjectSummariesForUser($user)->sum('links'))->toBe(3)
        ->and($analytics->topSubjectsForUser($user, 2))->toHaveCount(2)
        ->and($analytics->linksForUser($user, 'visits', limit: 2))->toHaveCount(2)
        ->and($analytics->paginateLinksForUser($user, 'recent', null, 'active', 'all', 1, 2, 'page', '/dakwah')->total())->toBe(0);
});

test('bounded page queries remain constant for empty, single and larger member libraries', function (): void {
    $user = User::factory()->create();
    $analytics = app(ShareTrackingAnalyticsService::class);
    $capture = static function () use ($analytics, $user): array {
        DB::enableQueryLog();
        DB::flushQueryLog();

        try {
            $page = $analytics->paginateLinksForUser($user, 'recent', null, 'all', 'all', 1, 5, 'page', '/dakwah');
            $queries = DB::getQueryLog();

            return [$page->total(), $page->count(), count($queries), $queries];
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    };

    [$emptyTotal, $emptyRows, $emptyQueries] = $capture();

    app(AffiliatesShareTrackingService::class)->attributedUrl($user, route('events.index'), 'Events');
    $link = AffiliateLink::query()->firstOrFail();
    [$singleTotal, $singleRows, $singleQueries] = $capture();

    foreach (range(1, 32) as $index) {
        AffiliateLink::query()->create([
            'affiliate_id' => $link->affiliate_id,
            'destination_url' => 'https://ilmu360.test/fixture/'.$index,
            'tracking_url' => 'https://ilmu360.test/r/fixture-'.$index,
            'custom_slug' => 'library-fixture-'.$index,
            'subject_type' => 'page',
            'subject_key' => 'page:fixture-'.$index,
            'subject_instance' => 'default',
        ]);
    }

    [$total, $rows, $queryCount, $queries] = $capture();
    [$warmTotal, $warmRows, $warmQueries] = $capture();

    expect([$emptyTotal, $emptyRows])->toBe([0, 0])
        ->and([$singleTotal, $singleRows])->toBe([1, 1])
        ->and([$total, $rows])->toBe([33, 5])
        ->and([$warmTotal, $warmRows])->toBe([33, 5])
        ->and($emptyQueries)->toBeLessThan($singleQueries)
        ->and($queryCount)->toBe($singleQueries)
        ->and($warmQueries)->toBe($singleQueries)
        ->and($queryCount)->toBeLessThanOrEqual(6);

    $pageQuery = collect($queries)->first(
        static fn (array $query): bool => str_contains($query['query'], 'link_metrics') && str_contains($query['query'], 'limit 5'),
    );

    expect($pageQuery)->not->toBeNull();

    $plan = DB::selectOne('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$pageQuery['query'], $pageQuery['bindings']);
    $explain = json_decode($plan->{'QUERY PLAN'}, true, flags: JSON_THROW_ON_ERROR);

    expect((int) $explain[0]['Plan']['Actual Rows'])->toBe(5)
        ->and($explain[0]['Execution Time'])->toBeGreaterThanOrEqual(0);
});
