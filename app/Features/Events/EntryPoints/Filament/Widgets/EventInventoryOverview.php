<?php

namespace App\Features\Events\EntryPoints\Filament\Widgets;

use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use App\Features\Events\Models\Event;
use App\Features\Events\Queries\PrimaryOccurrenceSql;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class EventInventoryOverview extends StatsOverviewWidget
{
    #[\Override]
    protected static bool $isLazy = true;

    #[\Override]
    protected static ?int $sort = 2;

    #[\Override]
    protected ?string $pollingInterval = '60s';

    #[\Override]
    protected ?string $heading = 'Event Overview';

    #[\Override]
    protected ?string $description = 'Operational counts for active public-facing events.';

    #[\Override]
    protected function getStats(): array
    {
        $now = now();
        $activeEvents = Event::query()->active();
        $schedule = (clone $activeEvents)
            ->selectRaw(PrimaryOccurrenceSql::column('starts_at', $activeEvents->getModel()->getTable()).' as primary_starts_at')
            ->toBase();

        $counts = $activeEvents->getConnection()->query()
            ->fromSub($schedule, 'active_event_schedule')
            ->selectRaw('count(case when primary_starts_at >= ? then 1 end) as upcoming, count(case when primary_starts_at < ? then 1 end) as past', [$now, $now])
            ->first();

        $upcomingEvents = (int) ($counts->upcoming ?? 0);
        $pastEvents = (int) ($counts->past ?? 0);

        $featuredOccurrences = EventOccurrence::query()
            ->where('is_featured', true)
            ->whereIn('event_id', $activeEvents->select($activeEvents->getModel()->getQualifiedKeyName()))
            ->count();

        return [
            Stat::make('Upcoming Events', $upcomingEvents)
                ->description('Active public events ahead')
                ->descriptionIcon('heroicon-m-calendar-days')
                ->color('primary'),
            Stat::make('Past Events', $pastEvents)
                ->description('Active public events completed')
                ->descriptionIcon('heroicon-m-clock')
                ->color('gray'),
            Stat::make('Featured Occurrences', $featuredOccurrences)
                ->description('Active public occurrence dates highlighted')
                ->descriptionIcon('heroicon-m-star')
                ->color('success'),
        ];
    }
}
