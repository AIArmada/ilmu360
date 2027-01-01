<?php

namespace App\Features\Contributions\EntryPoints\Filament\Resources\ContributionRequests;

use AIArmada\CommerceSupport\Persistence\VersionedCache;
use App\Features\Contributions\Api\ContributionReviewAccess;
use App\Features\Contributions\EntryPoints\Filament\Resources\ContributionRequests\Pages\ListContributionRequests;
use App\Features\Contributions\EntryPoints\Filament\Resources\ContributionRequests\Pages\ViewContributionRequest;
use App\Features\Contributions\EntryPoints\Filament\Resources\ContributionRequests\Schemas\ContributionRequestInfolist;
use App\Features\Contributions\EntryPoints\Filament\Resources\ContributionRequests\Support\ContributionRequestPresenter;
use App\Features\Contributions\EntryPoints\Filament\Resources\ContributionRequests\Tables\ContributionRequestsTable;
use App\Features\Contributions\Models\ContributionRequest;
use App\Models\User;
use App\Platform\Admin\FilamentResourceRegistry;
use App\Platform\Auditing\AuditsRelationManager;
use App\Platform\Ui\NavigationBadgeMemo;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class ContributionRequestResource extends Resource
{
    #[\Override]
    protected static ?string $model = ContributionRequest::class;

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    #[\Override]
    protected static ?string $recordTitleAttribute = null;

    #[\Override]
    public static function getRecordTitle(?Model $record): string|Htmlable|null
    {
        if (! $record instanceof ContributionRequest) {
            return parent::getRecordTitle($record);
        }

        return ContributionRequestPresenter::breadcrumbTitle($record);
    }

    #[\Override]
    protected static string|UnitEnum|null $navigationGroup = 'Moderation';

    #[\Override]
    protected static ?int $navigationSort = 2;

    #[\Override]
    public static function infolist(Schema $schema): Schema
    {
        return ContributionRequestInfolist::configure($schema);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return ContributionRequestsTable::configure($table);
    }

    /**
     * @return Builder<ContributionRequest>
     */
    #[\Override]
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<ContributionRequest> $query */
        $query = parent::getEloquentQuery();

        $query->with(['entity', 'proposer', 'reviewer', 'media']);

        if (! self::isUrusPanel()) {
            return $query;
        }

        $user = auth()->user();

        if (! $user instanceof User) {
            return $query->whereRaw('1 = 0');
        }

        $context = app(\App\Platform\Admin\Filament\UrusTenantContext::class);
        $tenant = $context->tenant();

        if (! $tenant instanceof \App\Platform\Admin\Filament\UrusTenant || ! $context->canAccessTenant($tenant)) {
            return $query->whereRaw('1 = 0');
        }

        $workspace = app(\App\Features\Contributions\Services\ContributionWorkspaceQuery::class);
        $query = $workspace->applyEntityScope($query, $tenant);

        return $query->where(static function (Builder $scoped) use ($user, $tenant, $workspace): void {
            $scoped->where('proposer_id', (string) $user->getKey())
                ->orWhere('reviewer_id', (string) $user->getKey())
                ->orWhere(static function (Builder $reviewable) use ($user, $tenant, $workspace): void {
                    $workspace->applyReviewableScope($reviewable, $user, $tenant);
                });
        });
    }

    #[\Override]
    public static function getRelations(): array
    {
        return [
            AuditsRelationManager::class,
        ];
    }

    #[\Override]
    public static function getPages(): array
    {
        return [
            'index' => ListContributionRequests::route('/'),
            'view' => ViewContributionRequest::route('/{record}'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        if (self::isUrusPanel()) {
            $user = auth()->user();

            if (! $user instanceof User) {
                return null;
            }

            $count = app(ContributionReviewAccess::class)->pendingRequestCount((string) $user->getKey());

            return $count > 0 ? (string) $count : null;
        }

        $count = app(NavigationBadgeMemo::class)->remember(
            static::class,
            static fn (): int => app(VersionedCache::class)->rememberInt(
                ContributionRequest::PENDING_COUNT_VERSION_KEY,
                'nav_badge:contribution_requests:pending:count',
                30,
                static fn (): int => ContributionRequest::query()
                    ->where('status', 'pending')
                    ->count(),
            ),
        );

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return self::getNavigationBadge() !== null ? 'warning' : null;
    }

    public static function flushNavigationBadgeCache(): void
    {
        app(NavigationBadgeMemo::class)->forget(static::class);
    }

    #[\Override]
    public static function canAccess(): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        if (self::isUrusPanel()) {
            return app(\App\Platform\Admin\Filament\UrusTenantContext::class)->canAccessFor($user);
        }

        return $user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']);
    }

    public static function isUrusPanel(): bool
    {
        return Filament::getCurrentPanel()?->getId() === FilamentResourceRegistry::PANEL_URUS;
    }

    #[\Override]
    public static function canViewAny(): bool
    {
        return self::canAccess();
    }

    #[\Override]
    public static function canView(Model $record): bool
    {
        if (! self::canAccess()) {
            return false;
        }

        return auth()->user()?->can('view', $record) ?? false;
    }
}
