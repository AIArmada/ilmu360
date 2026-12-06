<?php

namespace App\Features\Reports\EntryPoints\Filament\Resources\Reports\Schemas;

use App\Features\Reports\Actions\ResolveReportCategoryOptionsAction;
use App\Features\Reports\Actions\ResolveReportEntityMetadataAction;
use App\Models\User;
use App\Platform\Media\MediaEvidence;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class ReportForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Report')
                    ->components([
                        Select::make('reportable_type')
                            ->options(app(ResolveReportEntityMetadataAction::class)->options())
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set): void {
                                $category = $get('report_type');

                                if (! is_string($category) || $category === '') {
                                    return;
                                }

                                $entityType = $get('reportable_type');

                                if (! is_string($entityType) || $entityType === '') {
                                    return;
                                }

                                $options = app(ResolveReportCategoryOptionsAction::class)->handle($entityType);

                                if (! array_key_exists($category, $options)) {
                                    $set('report_type', null);
                                }
                            })
                            ->required(),
                        TextInput::make('reportable_id')
                            ->required()
                            ->maxLength(36),
                        Select::make('report_type')
                            ->options(fn (Get $get): array => app(ResolveReportCategoryOptionsAction::class)->handle(
                                is_string($get('reportable_type')) ? $get('reportable_type') : null,
                            ))
                            ->required(),
                        Textarea::make('message')
                            ->columnSpanFull()
                            ->maxLength(2000),
                        MediaEvidence::configureUpload(
                            SpatieMediaLibraryFileUpload::make(MediaEvidence::COLLECTION)
                                ->label('Evidence Files')
                                ->openable()
                                ->downloadable()
                                ->helperText('Upload screenshots, photos, or PDFs to support this report.'),
                        )
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('Resolution')
                    ->components([
                        Select::make('status')
                            ->options([
                                'open' => 'Open',
                                'triaged' => 'Triaged',
                                'resolved' => 'Resolved',
                                'dismissed' => 'Dismissed',
                            ])
                            ->required(),
                        Select::make('reporter_id')
                            ->getSearchResultsUsing(fn (string $search): array => User::query()->whereLike('email', '%'.$search.'%')->limit(50)->pluck('email', 'id')->all())
                            ->getOptionLabelUsing(fn (?string $value): ?string => Str::isUuid($value ?? '') ? User::query()->find($value)?->email : null)
                            ->searchable()
                            ->optionsLimit(50),
                        Select::make('reviewed_by_id')
                            ->getSearchResultsUsing(fn (string $search): array => User::query()->whereLike('email', '%'.$search.'%')->limit(50)->pluck('email', 'id')->all())
                            ->getOptionLabelUsing(fn (?string $value): ?string => Str::isUuid($value ?? '') ? User::query()->find($value)?->email : null)
                            ->searchable()
                            ->optionsLimit(50),
                        Textarea::make('resolution')
                            ->columnSpanFull()
                            ->maxLength(2000),
                    ])
                    ->columns(2),
            ]);
    }
}
