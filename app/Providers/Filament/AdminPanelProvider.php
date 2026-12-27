<?php

namespace App\Providers\Filament;

use AIArmada\Filament\Communications\FilamentCommunicationsPlugin;
use AIArmada\FilamentAddressing\FilamentAddressingPlugin;
use AIArmada\FilamentAffiliates\FilamentAffiliatesPlugin;
use AIArmada\FilamentAuthz\FilamentAuthzPlugin;
use AIArmada\FilamentCommerceSupport\FilamentCommerceSupportPlugin;
use AIArmada\FilamentContacting\FilamentContactingPlugin;
use AIArmada\FilamentEngagement\FilamentEngagementPlugin;
use AIArmada\FilamentEvents\FilamentEventsPlugin;
use AIArmada\FilamentInventory\FilamentInventoryPlugin;
use AIArmada\FilamentLinks\FilamentLinksPlugin;
use AIArmada\FilamentOrganizations\FilamentOrganizationsPlugin;
use AIArmada\FilamentPersons\FilamentPersonsPlugin;
use AIArmada\FilamentReferrals\FilamentReferralsPlugin;
use AIArmada\FilamentRewards\FilamentRewardsPlugin;
use AIArmada\FilamentSeating\FilamentSeatingPlugin;
use AIArmada\FilamentSignals\Concerns\TracksSignalsPanel;
use AIArmada\FilamentSignals\FilamentSignalsPlugin;
use AIArmada\FilamentTicketing\FilamentTicketingPlugin;
use AIArmada\Membership\Enums\MemberRole;
use App\Platform\Admin\EntryPoints\Filament\Pages\AdminDashboard;
use App\Platform\Admin\EntryPoints\Filament\Widgets\StatsOverview;
use App\Platform\Admin\FilamentPageRegistry;
use App\Platform\Admin\FilamentResourceRegistry;
use App\Platform\Admin\FilamentWidgetRegistry;
use App\Platform\Time\Http\Middleware\PersistAccountTimezone;
use App\Platform\Time\Http\Middleware\SetFilamentTimezone;
use App\Providers\Filament\Concerns\ResolvesPanelDomain;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Tapp\FilamentAuditing\FilamentAuditingPlugin;

class AdminPanelProvider extends PanelProvider
{
    use ResolvesPanelDomain;
    use TracksSignalsPanel;

    public function panel(Panel $panel): Panel
    {
        $adminDomain = $this->resolvePanelDomain('admin');
        $registeredResources = $this->app->make(FilamentResourceRegistry::class)->all();
        $registeredPages = $this->app->make(FilamentPageRegistry::class)->all();
        $registeredWidgets = $this->app->make(FilamentWidgetRegistry::class)->all();
        $authzPlugin = FilamentAuthzPlugin::make()
            ->centralApp()
            ->userRoleScopeMode('global_only');

        if ($this->shouldRegisterDynamicRoleScopeOptions()) {
            $authzPlugin->roleScopeOptionsUsing(
                fn (): array => collect(MemberRole::cases())->mapWithKeys(fn (MemberRole $role): array => [$role->value => $role->label()])->all()
            );
        }

        return $this->trackSignalsForPanel($panel, 'admin')
            ->default()
            ->id('admin')
            ->domain($adminDomain)
            ->path(filled($adminDomain) ? '' : 'admin')
            ->spa(hasPrefetching: true)
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->brandLogo(asset('images/logo-ilmu360.png'))
            ->brandLogoHeight('3rem')
            ->login()
            ->colors([
                'primary' => Color::Emerald,
                'gray' => Color::Slate,
            ])
            ->font('Figtree')
            ->darkMode(false)
            ->maxContentWidth('full')
            ->resources($registeredResources)
            ->pages([
                AdminDashboard::class,
                ...$registeredPages,
            ])
            ->widgets([
                StatsOverview::class,
                ...$registeredWidgets,
            ])
            ->plugins([
                FilamentSignalsPlugin::make(),
                $authzPlugin,
                FilamentAuditingPlugin::make(),
                FilamentAddressingPlugin::make(),
                FilamentContactingPlugin::make(),
                FilamentEngagementPlugin::make(),
                FilamentCommunicationsPlugin::make(),
                FilamentEventsPlugin::make(),
                FilamentOrganizationsPlugin::make(),
                FilamentCommerceSupportPlugin::make(),
                FilamentAffiliatesPlugin::make(),
                FilamentLinksPlugin::make(),
                FilamentInventoryPlugin::make(),
                FilamentSeatingPlugin::make(),
                FilamentPersonsPlugin::make(),
                FilamentTicketingPlugin::make(),
                FilamentRewardsPlugin::make(),
                FilamentReferralsPlugin::make(),
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                SetFilamentTimezone::class,
                PersistAccountTimezone::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }

    private function shouldRegisterDynamicRoleScopeOptions(): bool
    {
        if (! app()->runningInConsole()) {
            return true;
        }

        /** @var list<string> $arguments */
        $arguments = array_values(array_map(
            static fn (mixed $argument): string => (string) $argument,
            is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [],
        ));

        foreach ($arguments as $argument) {
            if (in_array($argument, ['config:cache', 'optimize'], true)) {
                return false;
            }
        }

        return true;
    }
}
