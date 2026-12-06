<?php

declare(strict_types=1);

namespace App\Features\Reports\EntryPoints\Filament\Resources\Reports\Pages;

use AIArmada\CommerceSupport\Features\Reporting\Api\ReportStatus;
use App\Features\Reports\EntryPoints\Filament\Resources\Reports\ReportResource;
use App\Features\Reports\Models\Report;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ListReports extends ListRecords
{
    #[\Override]
    protected static string $resource = ReportResource::class;

    #[\Override]
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    #[\Override]
    public function getDefaultActiveTab(): string|int|null
    {
        return ReportStatus::Open->value;
    }

    /**
     * @return array<string, Tab>
     */
    #[\Override]
    public function getTabs(): array
    {
        /** @var Collection<string, int|string> $counts */
        $counts = Report::query()
            ->toBase()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $countFor = static fn (string $status): string => (string) ($counts[$status] ?? 0);

        return [
            'open' => Tab::make('open')
                ->label(__('Open'))
                ->badge($countFor(ReportStatus::Open->value))
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', ReportStatus::Open->value)),
            'triaged' => Tab::make('triaged')
                ->label(__('Triaged'))
                ->badge($countFor(ReportStatus::Triaged->value))
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', ReportStatus::Triaged->value)),
            'resolved' => Tab::make('resolved')
                ->label(__('Resolved'))
                ->badge($countFor(ReportStatus::Resolved->value))
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', ReportStatus::Resolved->value)),
            'dismissed' => Tab::make('dismissed')
                ->label(__('Dismissed'))
                ->badge($countFor(ReportStatus::Dismissed->value))
                ->badgeColor('gray')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', ReportStatus::Dismissed->value)),
            'all' => Tab::make('all')
                ->label(__('All'))
                ->badgeColor('gray'),
        ];
    }
}
