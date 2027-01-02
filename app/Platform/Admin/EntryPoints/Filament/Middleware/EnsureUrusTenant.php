<?php

declare(strict_types=1);

namespace App\Platform\Admin\EntryPoints\Filament\Middleware;

use App\Models\User;
use App\Platform\Admin\Filament\UrusTenant;
use App\Platform\Admin\Filament\UrusTenantResolver;
use App\Platform\Admin\FilamentResourceRegistry;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

final readonly class EnsureUrusTenant
{
    public function __construct(
        private UrusTenantResolver $tenants,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $panel = Filament::getCurrentOrDefaultPanel();

        if ($panel?->getId() !== FilamentResourceRegistry::PANEL_URUS) {
            return $next($request);
        }

        $tenant = Filament::getTenant();

        if (! $tenant instanceof UrusTenant) {
            abort(404);
        }

        $user = Filament::auth()->user();

        if (! $user instanceof User || ! $this->tenants->canAccess($user, $tenant)) {
            abort(404);
        }

        return $next($request);
    }
}
