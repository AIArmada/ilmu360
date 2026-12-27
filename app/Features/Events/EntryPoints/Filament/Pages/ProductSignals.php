<?php

declare(strict_types=1);

namespace App\Features\Events\EntryPoints\Filament\Pages;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\DataHealth;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\EventExplorer;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\LiveActivityReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\SignalsDashboard;
use AIArmada\Signals\Authorization\SignalPermission;
use App\Features\Events\Api\ProductSignalsDashboardCache;
use App\Features\Events\Api\ProductSignalsInsights;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * @phpstan-import-type ProductSignalsDashboard from \App\Features\Events\Api\ProductSignalsInsights
 */
final class ProductSignals extends Page
{
    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBarSquare;

    #[\Override]
    protected static string|UnitEnum|null $navigationGroup = 'Insights';

    #[\Override]
    protected static ?int $navigationSort = 10;

    #[\Override]
    protected static ?string $title = 'Product Signals';

    #[\Override]
    protected string $view = 'filament.pages.product-signals';

    /** @var ProductSignalsDashboard */
    public array $report = [
        'zero_result_filters' => [],
        'search_to_result' => [
            'searches' => 0,
            'with_results' => 0,
            'rate' => 0.0,
        ],
        'moderation_minutes' => [
            'median' => 0.0,
            'p90' => 0.0,
        ],
        'imminent_pending' => 0,
    ];

    /** @var array<string, string> */
    public array $reportLinks = [];

    public static function canAccess(): bool
    {
        return FilamentGate::allows(SignalPermission::ReportView);
    }

    public function mount(
        ProductSignalsInsights $insights,
        ProductSignalsDashboardCache $dashboardCache,
    ): void {
        $this->report = $dashboardCache->rememberDashboard(
            fn (): array => $insights->dashboard(),
        );

        foreach ([
            'Signals Dashboard' => SignalsDashboard::class,
            'Event Explorer' => EventExplorer::class,
            'Mobile screen views' => EventExplorer::class,
            'Client activity' => EventExplorer::class,
            'Client versions' => EventExplorer::class,
            'Live Activity' => LiveActivityReport::class,
            'Data Health' => DataHealth::class,
        ] as $label => $page) {
            if ($page::canAccess()) {
                $this->reportLinks[$label] = $page::getUrl(
                    match ($label) {
                        'Mobile screen views' => ['preset' => 'mobile-screens'],
                        'Client activity' => ['preset' => 'client-activity'],
                        'Client versions' => ['preset' => 'client-versions'],
                        default => [],
                    },
                    panel: 'admin',
                );
            }
        }
    }
}
