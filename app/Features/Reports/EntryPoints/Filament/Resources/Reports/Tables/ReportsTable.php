<?php

namespace App\Features\Reports\EntryPoints\Filament\Resources\Reports\Tables;

use AIArmada\CommerceSupport\Features\Reporting\Api\ReportStatus;
use App\Features\Reports\Actions\DeleteReportsAction;
use App\Features\Reports\Actions\ResolveReportCategoryOptionsAction;
use App\Features\Reports\Actions\ResolveReportEntityMetadataAction;
use App\Features\Reports\EntryPoints\Filament\Resources\Reports\ReportResource;
use App\Features\Reports\EntryPoints\Filament\Resources\Reports\Support\ReportModerationActions;
use App\Features\Reports\Models\Report;
use App\Features\Reports\Support\ReportPresenter;
use App\Shared\Auth\AccountActor;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ReportsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->afterQuery(function (EloquentCollection $records): EloquentCollection {
                app(ReportPresenter::class)->preload($records->filter(static fn ($record): bool => $record instanceof Report)->all());

                return $records;
            }))
            ->defaultSort('created_at', 'desc')
            ->columns([
                SpatieMediaLibraryImageColumn::make('evidence')
                    ->label('Evidence')
                    ->collection('evidence')
                    ->conversion('thumb')
                    ->square()
                    ->size(52),
                TextColumn::make('reportable_type')
                    ->label('Type')
                    ->badge()
                    ->sortable(),
                TextColumn::make('entity_subject')
                    ->label('Subject')
                    ->state(fn (Report $record): string => ReportPresenter::entityTitle($record))
                    ->url(fn (Report $record): ?string => ReportPresenter::entityAdminUrl($record))
                    ->openUrlInNewTab(),
                TextColumn::make('report_type')
                    ->badge()
                    ->formatStateUsing(function (?string $state, Report $record): string {
                        if (! is_string($state) || $state === '') {
                            return '-';
                        }

                        return app(ResolveReportCategoryOptionsAction::class)->handle((string) $record->reportable_type)[$state]
                            ?? Str::headline($state);
                    })
                    ->sortable(),
                TextColumn::make('message')
                    ->label('Details')
                    ->limit(60)
                    ->wrap()
                    ->tooltip(fn (Report $record): ?string => $record->message)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('message', 'like', '%'.$search.'%'))
                    ->placeholder('-'),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (Report $record): string => $record->status->label())
                    ->color(fn (Report $record): string => match ($record->status) {
                        ReportStatus::Open => 'danger',
                        ReportStatus::Triaged => 'warning',
                        ReportStatus::Resolved => 'success',
                        ReportStatus::Dismissed => 'gray',
                    })
                    ->sortable(),
                TextColumn::make('reporter.email')
                    ->label('Reporter')
                    ->searchable()
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('reviewedBy.email')
                    ->label('Handled by')
                    ->searchable()
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('reportable_type')
                    ->options(app(ResolveReportEntityMetadataAction::class)->options()),
                SelectFilter::make('report_type')
                    ->options(app(ResolveReportCategoryOptionsAction::class)->handle()),
                SelectFilter::make('status')
                    ->options([
                        'open' => 'Open',
                        'triaged' => 'Triaged',
                        'resolved' => 'Resolved',
                        'dismissed' => 'Dismissed',
                    ]),
            ])
            ->recordActions([
                ReportModerationActions::triageAction(),
                ReportModerationActions::resolveAction(),
                ReportModerationActions::dismissAction(),
                ReportModerationActions::reopenAction(),
                ReportModerationActions::openEntityAction(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords('delete')
                        ->using(function (Collection $records): void {
                            $actor = Filament::auth()->user();
                            abort_unless($actor instanceof AccountActor, 403);

                            app(DeleteReportsAction::class)->handle($records->pluck('id')->all(), $actor);

                            ReportResource::flushNavigationBadgeCache();

                            Notification::make()
                                ->success()
                                ->title(__('Reports deleted'))
                                ->send();
                        }),
                ]),
            ]);
    }
}
