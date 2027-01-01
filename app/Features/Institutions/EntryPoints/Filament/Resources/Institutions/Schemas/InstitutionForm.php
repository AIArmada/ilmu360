<?php

namespace App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\Schemas;

use AIArmada\Contacting\Enums\ContactMethodType;
use AIArmada\Contacting\Enums\ContactPurpose;
use AIArmada\Contacting\Enums\SocialPlatform;
use AIArmada\Contacting\Support\SocialProfileConfig;
use AIArmada\FilamentContacting\Features\ContactMethods\EntryPoints\Filament\Schemas\ContactMethodRepeaterSchema;
use App\Features\Events\Api\PublicSubmissionLockSweeper;
use App\Features\Institutions\Api\Enums\InstitutionNameType;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Api\Enums\InstitutionType;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Support\InstitutionFacilities;
use App\Models\User;
use App\Platform\Ui\Forms\AddressFields;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class InstitutionForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Profile')
                    ->components([
                        Select::make('type')
                            ->options(InstitutionType::class)
                            ->required(),
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255),
                        Repeater::make('names')
                            ->schema([
                                Select::make('name_type')
                                    ->options(InstitutionNameType::class)
                                    ->required()
                                    ->live(),
                                TextInput::make('full_name')
                                    ->required()
                                    ->maxLength(255),
                                TextInput::make('language_code')
                                    ->maxLength(10)
                                    ->default('ms'),
                                Toggle::make('is_primary')
                                    ->default(false)
                                    ->fixIndistinctState(),
                            ])
                            ->columns(2)
                            ->defaultItems(0)
                            ->addActionLabel('Add alternative name'),
                        TextInput::make('slug')
                            ->required(fn (string $operation): bool => $operation !== 'create')
                            ->hidden(fn (string $operation): bool => $operation === 'create')
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        RichEditor::make('description')
                            ->columnSpanFull()
                            ->maxLength(5000),
                    ])
                    ->columns(2),
                Section::make('Media')
                    ->components([
                        SpatieMediaLibraryFileUpload::make('logo')
                            ->collection('logo')
                            ->image()
                            ->imageEditor()
                            ->avatar()
                            ->conversion('thumb')
                            ->helperText('Institution logo (recommended: 400x400)'),
                        SpatieMediaLibraryFileUpload::make('cover')
                            ->collection('cover')
                            ->label('Cover Image')
                            ->image()
                            ->imageEditor()
                            ->imageAspectRatio('16:9')
                            ->automaticallyOpenImageEditorForAspectRatio()
                            ->imageEditorAspectRatioOptions(['16:9'])
                            ->automaticallyCropImagesToAspectRatio()
                            ->responsiveImages()
                            ->conversion('banner')
                            ->helperText('Main image (recommended: 1200x675)'),
                        SpatieMediaLibraryFileUpload::make('gallery')
                            ->collection('gallery')
                            ->multiple()
                            ->reorderable()
                            ->image()
                            ->conversion('gallery_thumb')
                            ->responsiveImages()
                            ->columnSpanFull()
                            ->helperText('Additional images for gallery'),
                    ])
                    ->columns(2),
                Section::make('Contact')
                    ->components([
                        Repeater::make('contactMethods')
                            ->relationship()
                            ->saveRelationshipsUsing(null)
                            ->dehydrated()
                            ->schema([
                                Select::make('type')
                                    ->options(ContactMethodType::options())
                                    ->required()
                                    ->live(),
                                ...ContactMethodRepeaterSchema::valueFields(),
                                Select::make('purpose')
                                    ->options(ContactPurpose::options())
                                    ->default(ContactPurpose::General->value)
                                    ->required(),
                                Toggle::make('is_public')
                                    ->label('Public')
                                    ->default(true),
                            ])
                            ->columns(4)
                            ->orderColumn('sort_order')
                            ->mutateRelationshipDataBeforeFillUsing(fn (array $data): array => ContactMethodRepeaterSchema::normalizeRowsForFill($data))
                            ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => ContactMethodRepeaterSchema::normalizeRowsForSave($data))
                            ->mutateRelationshipDataBeforeSaveUsing(fn (array $data): array => ContactMethodRepeaterSchema::normalizeRowsForSave($data))
                            ->itemLabel(fn (array $state): string => ContactMethodRepeaterSchema::itemLabel($state)),
                    ]),
                Section::make('Location')
                    ->statePath('address')
                    ->components(AddressFields::addressFields(
                        includeCountryField: true,
                        showCountryField: false,
                        requireCountryField: true,
                    ))
                    ->columns(2),
                Section::make('Facilities')
                    ->components([
                        CheckboxList::make('facilities')
                            ->label('Enabled facilities')
                            ->options(InstitutionFacilities::options())
                            // Read from the record: the default options state cast stringifies
                            // the stored flag map (true becomes '1', false is dropped) before
                            // this formatter runs, so hydrated state is already lossy.
                            ->formatStateUsing(static fn (mixed $state, ?Institution $record): array => self::enabledFacilityCodes($record->facilities ?? $state))
                            ->dehydrateStateUsing(static fn (mixed $state, Get $get): ?array => self::mergeFacilityLists($state, $get('facilities_disabled')))
                            ->live()
                            ->disableOptionWhen(fn (string $value, Get $get): bool => in_array($value, (array) $get('facilities_disabled'), true))
                            ->columns(2)
                            ->helperText('Facilities explicitly available at this institution. Unchecked facilities are inherited from linked operated venues and spaces.'),
                        CheckboxList::make('facilities_disabled')
                            ->label('Explicitly disabled facilities')
                            ->options(InstitutionFacilities::options())
                            ->formatStateUsing(static fn (mixed $state, ?Institution $record): array => self::disabledFacilityCodes($record?->facilities))
                            ->dehydrated(false)
                            ->live()
                            ->disableOptionWhen(fn (string $value, Get $get): bool => in_array($value, (array) $get('facilities'), true))
                            ->columns(2)
                            ->helperText('Negative overrides: these stay off even when a linked operated venue or space provides them.'),
                    ]),
                Section::make('Provenance')
                    ->components([
                        TextInput::make('source')
                            ->disabled()
                            ->dehydrated(false)
                            ->placeholder('-'),
                        TextInput::make('external_ref')
                            ->label('External ref')
                            ->disabled()
                            ->dehydrated(false)
                            ->placeholder('-'),
                        TextInput::make('imported_at')
                            ->label('Imported at')
                            ->disabled()
                            ->dehydrated(false)
                            ->placeholder('-')
                            ->formatStateUsing(static fn (mixed $state): ?string => $state instanceof \DateTimeInterface ? $state->format('Y-m-d H:i:s P') : (is_string($state) ? $state : null)),
                    ])
                    ->visible(fn (string $operation): bool => $operation !== 'create')
                    ->columns(3),
                Section::make('Status')
                    ->components([
                        Select::make('status')
                            ->options(InstitutionStatus::class)
                            ->disabled(static function (): bool {
                                $user = auth()->user();

                                return ! $user instanceof User || ! $user->canPublishDirectoryUpdates();
                            })
                            ->required(),
                        Toggle::make('allow_public_event_submission')
                            ->label('Allow Public Event Submission')
                            ->disabled(fn (?Institution $record, string $operation): bool => ! self::canManagePublicSubmissionToggle($record, $operation))
                            ->helperText(fn (?Institution $record, string $operation): string => self::publicSubmissionHelperText($record, $operation)),
                    ])
                    ->columns(1),
                Section::make('Social Media')
                    ->components([
                        Repeater::make('socialProfiles')
                            ->relationship()
                            ->saveRelationshipsUsing(null)
                            ->dehydrated()
                            ->schema([
                                Select::make('platform')
                                    ->options(SocialPlatform::options())
                                    ->searchable()
                                    ->required()
                                    ->live()
                                    ->columnSpan(1),
                                TextInput::make('handle')
                                    ->label('Username / Handle')
                                    ->required()
                                    ->placeholder('username or https://...')
                                    ->live()
                                    ->afterStateUpdated(function (Get $get, Set $set, ?string $state): void {
                                        if ($state === null || $state === '' || ! str_contains($state, '://')) {
                                            return;
                                        }
                                        $platform = $get('platform');
                                        if ($platform === null || $platform === '') {
                                            return;
                                        }
                                        $platformValue = $platform instanceof SocialPlatform ? $platform->value : $platform;
                                        $extracted = app(SocialProfileConfig::class)->extractHandle($platformValue, $state);
                                        if ($extracted !== null) {
                                            $set('handle', $extracted);
                                        }
                                    })
                                    ->columnSpan(1)
                                    ->visible(function (Get $get): bool {
                                        $platform = $get('platform');
                                        if ($platform === null || $platform === '') {
                                            return false;
                                        }
                                        $value = $platform instanceof SocialPlatform ? $platform->value : $platform;

                                        return $value !== SocialPlatform::Website->value && $value !== SocialPlatform::Other->value;
                                    }),
                                Placeholder::make('profile_url')
                                    ->label('Profile URL')
                                    ->content(function (Get $get): ?string {
                                        $platform = $get('platform');
                                        $handle = $get('handle');
                                        if (! is_string($handle) || $handle === '') {
                                            return null;
                                        }
                                        $value = $platform instanceof SocialPlatform ? $platform->value : $platform;

                                        return app(SocialProfileConfig::class)->buildUrl($value, $handle);
                                    })
                                    ->columnSpanFull()
                                    ->visible(function (Get $get): bool {
                                        $platform = $get('platform');
                                        if ($platform === null || $platform === '') {
                                            return false;
                                        }
                                        $value = $platform instanceof SocialPlatform ? $platform->value : $platform;

                                        return $value !== SocialPlatform::Website->value && $value !== SocialPlatform::Other->value;
                                    }),
                                TextInput::make('url')
                                    ->label('URL')
                                    ->required()
                                    ->url()
                                    ->maxLength(255)
                                    ->columnSpanFull()
                                    ->visible(function (Get $get): bool {
                                        $platform = $get('platform');
                                        if ($platform === null || $platform === '') {
                                            return false;
                                        }
                                        $value = $platform instanceof SocialPlatform ? $platform->value : $platform;

                                        return $value === SocialPlatform::Website->value || $value === SocialPlatform::Other->value;
                                    }),
                            ])
                            ->columns(2)
                            ->orderColumn('sort_order')
                            ->itemLabel(function (array $state): ?string {
                                $platform = $state['platform'] ?? null;

                                if ($platform instanceof SocialPlatform) {
                                    return $platform->label();
                                }

                                if (is_string($platform)) {
                                    return SocialPlatform::tryFrom($platform)?->label() ?? $platform;
                                }

                                return null;
                            }),
                    ]),
            ]);
    }

    /**
     * @return list<string>
     */
    private static function enabledFacilityCodes(mixed $state): array
    {
        if (! is_array($state)) {
            return [];
        }

        if (array_is_list($state)) {
            return array_values(array_intersect(
                array_filter($state, is_string(...)),
                InstitutionFacilities::codes(),
            ));
        }

        $codes = [];

        foreach ($state as $code => $enabled) {
            if ($enabled === true && is_string($code) && array_key_exists($code, InstitutionFacilities::options())) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * @return list<string>
     */
    private static function disabledFacilityCodes(mixed $state): array
    {
        if (! is_array($state) || array_is_list($state)) {
            return [];
        }

        $codes = [];

        foreach ($state as $code => $enabled) {
            if ($enabled === false && is_string($code) && array_key_exists($code, InstitutionFacilities::options())) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * @return array<string, bool>|null
     */
    private static function mergeFacilityLists(mixed $enabled, mixed $disabled): ?array
    {
        $map = [];

        foreach (is_array($enabled) ? $enabled : [] as $code) {
            if (is_string($code) && array_key_exists($code, InstitutionFacilities::options())) {
                $map[$code] = true;
            }
        }

        foreach (is_array($disabled) ? $disabled : [] as $code) {
            if (is_string($code) && array_key_exists($code, InstitutionFacilities::options())) {
                $map[$code] = false;
            }
        }

        return $map === [] ? null : $map;
    }

    private static function canManagePublicSubmissionToggle(?Institution $record, string $operation): bool
    {
        if ($operation !== 'edit' || ! $record instanceof Institution) {
            return false;
        }

        if (! self::hasPublicSubmissionToggleAccess()) {
            return false;
        }

        if (! $record->allow_public_event_submission) {
            return true;
        }

        return app(PublicSubmissionLockSweeper::class)->institutionEligibility((string) $record->getKey())->eligible;
    }

    private static function hasPublicSubmissionToggleAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']);
    }

    private static function publicSubmissionHelperText(?Institution $record, string $operation): string
    {
        if ($operation !== 'edit') {
            return 'Public event submission defaults to enabled on create.';
        }

        if (! $record instanceof Institution) {
            return 'Use this toggle to control whether the public can submit events for this institution.';
        }

        if (! self::hasPublicSubmissionToggleAccess()) {
            return 'Only global admins can change this setting.';
        }

        if (! $record->allow_public_event_submission) {
            return 'Enabled means anyone can submit. Disabled means only institution members can submit.';
        }

        $eligibility = app(PublicSubmissionLockSweeper::class)->institutionEligibility((string) $record->getKey());

        if ($eligibility->eligible) {
            return 'Turn this off to shift submission responsibility entirely to institution members.';
        }

        return 'Cannot turn this off yet: '.implode(' ', $eligibility->reasons);
    }
}
