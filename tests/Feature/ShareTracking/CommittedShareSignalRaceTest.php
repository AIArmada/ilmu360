<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
// R2 real-driver proof: two independent drain workers race the same
// committed-share signal log on the isolated PostgreSQL 19 and
// apply every signal exactly once with no stale overwrite: a stale
// worker can neither double-apply nor drag the cursor backwards.
// Timing is never asserted.
//
// Guarded test-only worker databases: loopback isolated ports/databases
// only. Never the live application database (ilmu360 / 127.0.0.1:5432).

use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use App\Features\ShareTracking\Api\CommittedShareSignals;
use App\Features\ShareTracking\Models\ShareCohortProjection;
use App\Features\ShareTracking\Models\ShareSignalReaderCursor;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Services\CommittedShareSignalProducer;
use App\Features\ShareTracking\Support\CommittedShareSignal;
use App\Models\User;
use App\Shared\ShareTracking\ShareRequestContext;
use Illuminate\Http\Request;
use Tests\Feature\ShareTracking\ShareMetricRaceHarness;
use Tests\Support\CommittedShareConsentFixture;
use Tests\TestCase;

function cssDrainRaceCase(TestCase $testCase): void
{
    [$database, $previous] = ShareMetricRaceHarness::worker('cssdrain');

    try {
        $pageUrl = route('events.index');

        $member = User::factory()->create(['email' => 'css-drain@example.test']);
        $link = ShareMetricRaceHarness::link($member, $pageUrl);

        CommittedShareConsentFixture::grant();

        // Four shares accepted with consent, then processed by the package worker.
        foreach (['copy_link', 'whatsapp', 'telegram', 'threads'] as $provider) {
            app(AffiliatesShareTrackingService::class)->recordShareAction(
                $provider,
                $member,
                (string) $link->custom_slug,
                ShareRequestContext::fromRequest(Request::create($pageUrl, 'POST')),
            );
        }

        CommittedShareConsentFixture::process();

        expect(AffiliateTouchpoint::query()->where('touchpoint_type', 'outbound_share')->count())->toBe(4)
            ->and(SignalEvent::query()->where('event_name', CommittedShareSignalProducer::EVENT_NAME)->count())->toBe(4);

        [$first, $second] = ShareMetricRaceHarness::runRace([
            'database' => $database,
            'app_url' => (string) config('app.url'),
            'mode' => 'drain',
            'payload' => ['batch' => 25],
        ]);

        expect($first['failed'] ?? 1)->toBe(0)
            ->and($second['failed'] ?? 1)->toBe(0)
            ->and(($first['processed'] ?? 0) + ($second['processed'] ?? 0))->toBeGreaterThanOrEqual(4)
            ->and(ShareCohortProjection::query()->count())->toBe(4)
            ->and(ShareCohortProjection::query()->distinct()->count('business_key'))->toBe(4);

        $cursor = ShareSignalReaderCursor::query()
            ->where('reader_name', CommittedShareSignal::READER_NAME)
            ->firstOrFail();

        // Every signal applied exactly once; the cursor sits at the end.
        expect((int) $cursor->processed_total)->toBe(4)
            ->and($cursor->last_signal_event_id)->not->toBeNull();

        // A quiet drain afterwards is a verified no-op: no ghost backlog.
        expect(app(CommittedShareSignals::class)->drain(25))
            ->toBe(['processed' => 0, 'projected' => 0, 'failed' => 0]);
    } finally {
        ShareMetricRaceHarness::teardown($database, $previous);
    }
}

$label = 'isolated PostgreSQL';
it("fences concurrent committed-share drains to exactly-once projections on {$label}", function (): void {
    cssDrainRaceCase($this);
});
