<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use AIArmada\FilamentSignals\Concerns\TracksSignalsPanel;
use App\Platform\Admin\EntryPoints\Filament\Middleware\EnsureUrusTenant;
use App\Platform\Admin\EntryPoints\Filament\Pages\UrusDashboard;
use App\Platform\Admin\Filament\UrusPanel;
use App\Platform\Admin\Filament\UrusTenant;
use App\Platform\Admin\Filament\UrusTenantResolver;
use App\Platform\Admin\FilamentPageRegistry;
use App\Platform\Admin\FilamentResourceRegistry;
use App\Platform\Admin\FilamentWidgetRegistry;
use App\Platform\Time\Http\Middleware\PersistAccountTimezone;
use App\Platform\Time\Http\Middleware\SetFilamentTimezone;
use App\Providers\Filament\Concerns\ResolvesPanelDomain;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class UrusPanelProvider extends PanelProvider
{
    use ResolvesPanelDomain;
    use TracksSignalsPanel;

    #[\Override]
    public function register(): void
    {
        Filament::registerPanel(
            fn (): Panel => $this->panel(UrusPanel::make()),
        );
    }

    public function panel(Panel $panel): Panel
    {
        $urusDomain = $this->resolvePanelDomain('urus');
        $registeredResources = $this->app->make(FilamentResourceRegistry::class)->all(FilamentResourceRegistry::PANEL_URUS);
        $registeredPages = $this->app->make(FilamentPageRegistry::class)->all(FilamentPageRegistry::PANEL_URUS);
        $registeredWidgets = $this->app->make(FilamentWidgetRegistry::class)->all(FilamentWidgetRegistry::PANEL_URUS);

        return $this->trackSignalsForPanel($panel, 'urus')
            ->id('urus')
            ->domain($urusDomain)
            ->path(filled($urusDomain) ? '' : 'urus')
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
            ->tenant(UrusTenant::class)
            ->resolveTenantUsing(static function (string $key): UrusTenant {
                $tenant = app(UrusTenantResolver::class)->find($key);

                if (! $tenant instanceof UrusTenant) {
                    throw (new ModelNotFoundException)->setModel(UrusTenant::class, [$key]);
                }

                return $tenant;
            })
            ->searchableTenantMenu()
            ->tenantMiddleware([
                EnsureUrusTenant::class,
            ], isPersistent: true)
            ->resources($registeredResources)
            ->widgets($registeredWidgets)
            ->pages([
                UrusDashboard::class,
                ...$registeredPages,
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
            ->topNavigation()
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
