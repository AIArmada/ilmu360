<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\DataHealth;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\EventExplorer;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Api\ReportExportRead;
use AIArmada\Signals\Features\Reporting\Api\ReportExportRequest;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExportArtifact;
use AIArmada\Signals\Features\Reporting\Support\ReportExportArtifactStatus;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

it('reports consented mobile observations in the native admin explorer and invalidates generated exports on withdrawal', function (): void {
    expect(DB::transactionLevel())->toBe(0);
    Storage::fake((string) config('commerce-support.filesystem.disk'));

    $url = '/api/v1/mobile/telemetry/consent';
    $this->withHeader('X-Ilmu360-Client-Origin', 'ipados');
    $grant = $this->postJson($url, ['decision' => 'allow'])->assertOk();
    $property = TrackedProperty::query()->where('write_key', $grant->json('data.write_key'))->sole();
    $event = [
        'event_name' => 'custom.mobile.screen',
        'event_category' => 'screen_view',
        'idempotency_key' => 'native-report-screen',
        'anonymous_id' => 'native-report-visitor',
        'session_identifier' => 'native-report-session',
        'consent_token' => $grant->json('data.consent_token'),
        'consent_revision' => $grant->json('data.consent_revision'),
        'properties' => ['client_origin' => 'mobile', 'client_platform' => 'ipados', 'app_version' => '1.0.0', 'app_build' => '42', 'screen' => 'catalog-report'],
    ];

    $this->withHeader('Origin', (string) config('app.url'))
        ->postJson($grant->json('data.batch_endpoint'), [
            'write_key' => $grant->json('data.write_key'),
            'events' => [$event],
        ])->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');
    $this->artisan('signals:process-inbox')->assertSuccessful();
    expect(SignalEvent::query()->where('event_name', 'custom.mobile.screen')->count())->toBe(1);

    $date = now($property->timezone ?? 'UTC')->toDateString();
    $query = new AnalyticsQuery($date, $date, propertyId: $property->id, eventNames: ['custom.mobile.screen'], dimensions: ['screen', 'client_platform']);
    $rows = OwnerContext::withOwner(null, fn (): array => app(AnalyticsRead::class)->query($query)['rows']);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['dimensions'])->toMatchArray(['screen' => 'catalog-report', 'client_platform' => 'ipados'])
        ->and((int) $rows[0]['value'])->toBe(1);

    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');
    $this->flushHeaders()->actingAs($administrator)
        ->get(EventExplorer::getUrl([
            'preset' => 'mobile-screens',
            'trackedPropertyId' => $property->id,
            'dateFrom' => $date,
            'dateTo' => $date,
        ], panel: 'admin'))->assertSuccessful()
        ->assertSee('Recorded screen observations grouped by screen and platform.')
        ->assertSee('catalog-report');

    $this->get(DataHealth::getUrl(['trackedPropertyId' => $property->id], panel: 'admin'))
        ->assertSuccessful()->assertSee('Pending projection work');

    $exports = app(ReportExportRequest::class);
    $read = app(ReportExportRead::class);
    $id = OwnerContext::withOwner(null, fn (): string => $exports->run($query, 'json', $administrator));
    $this->artisan('signals:process-report-exports')->assertSuccessful();
    $artifact = SignalReportExportArtifact::query()->globalOnly()->where('export_id', $id)->sole();
    expect($artifact->status)->toBe(ReportExportArtifactStatus::Published);

    $output = OwnerContext::withOwner(null, fn (): array => $read->download($id, $administrator));
    expect($output['format'])->toBe('json');

    ob_start();

    try {
        OwnerContext::withOwner(null, fn () => $output['stream']());
        $content = (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }

    expect($content)->toContain('catalog-report', 'ipados');
    $staleStream = OwnerContext::withOwner(null, fn (): array => $read->download($id, $administrator))['stream'];

    $pending = OwnerContext::withOwner(null, fn (): string => $exports->run($query, 'csv', $administrator));
    $this->flushHeaders()->withHeader('X-Ilmu360-Client-Origin', 'ipados')
        ->withHeader('X-Signals-Consent-Handle', $grant->json('data.consent_handle'))
        ->postJson($url, ['decision' => 'deny'])->assertOk()->assertJsonPath('data.allowed', false);
    expect(fn () => OwnerContext::withOwner(null, fn (): array => $read->download($id, $administrator)))
        ->toThrow(ModelNotFoundException::class)
        ->and(fn () => OwnerContext::withOwner(null, fn (): array => $read->status($pending, $administrator)))
        ->toThrow(ModelNotFoundException::class);

    ob_start();

    try {
        expect(fn () => OwnerContext::withOwner(null, $staleStream))->toThrow(ModelNotFoundException::class)
            ->and(ob_get_contents())->toBe('');
    } finally {
        ob_end_clean();
    }

    expect($artifact->refresh()->status)->toBe(ReportExportArtifactStatus::CleanupPending);
    $this->artisan('signals:cleanup-report-export-artifacts')->assertSuccessful();
    expect($artifact->refresh()->status)->toBe(ReportExportArtifactStatus::Deleted);
});
