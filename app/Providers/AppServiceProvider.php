<?php

namespace App\Providers;

use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Policies\TrackedPropertyPolicy;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use App\Features\SlugRedirects\Api\PublicSlugLookup;
use App\Host\Affiliates\EloquentAffiliateSnapshotPersistence;
use App\Host\Pango\ShareCards\PangoShareCardRenderer;
use App\Host\Typesense\TypesenseHealthProbe;
use App\Models\User;
use App\Platform\Addressing\Policies\AddressAreaPolicy;
use App\Platform\Addressing\Policies\AddressCountryPolicy;
use App\Platform\Api\Admin\AdminValidateOnlyRemediationEnricher;
use App\Platform\Api\ApiErrorDetailsEnricher;
use App\Platform\ApiDocumentation\RequestExampleRegistry;
use App\Platform\Auditing\AuditRecorder;
use App\Platform\Auditing\EloquentAuditRecorder;
use App\Platform\Auditing\Models\Audit as FilamentAudit;
use App\Platform\Auditing\Policies\FilamentAuditPolicy;
use App\Platform\Auth\PassportKeyProvisioner;
use App\Platform\Captcha\NullCaptchaVerifier;
use App\Platform\Captcha\TurnstileVerifier;
use App\Platform\Language\Api\LanguageOptions;
use App\Platform\Language\DatabaseLanguageCatalog;
use App\Platform\Language\EloquentLanguageOptions;
use App\Platform\Location\Api\AddressCatalog;
use App\Platform\Location\EloquentAddressCatalog;
use App\Platform\Location\LocationSlugResolver;
use App\Platform\Location\VisitorCountryResolver;
use App\Platform\Mcp\EntryPoints\Http\OAuthRegisterController;
use App\Platform\Mcp\McpSurfaceRegistry;
use App\Platform\Media\EloquentMediaCollectionSync;
use App\Platform\Media\MediaCollectionSync;
use App\Platform\Media\MediaFileNamer;
use App\Platform\Models\SlugOrUuidResolver;
use App\Platform\Routing\PublicSlugRegistry;
use App\Platform\Routing\PublicSlugResource;
use App\Platform\Search\ReconcileSearchIndexJob;
use App\Platform\Telemetry\EntryPoints\ApiDocumentation\MobileTelemetryRequestExampleContributor;
use App\Platform\Telemetry\ProductSignalRecorder;
use App\Platform\Telemetry\SignalSchemaRegistry;
use App\Platform\Time\DefaultUserDateTimeFormatter;
use App\Platform\Ui\ContentVersionedJs;
use App\Platform\Ui\Forms\AddressFields;
use App\Platform\Ui\NavigationBadgeMemo;
use App\Shared\Cache\SelectionCatalog;
use App\Shared\Cache\SelectionCatalogCache;
use App\Shared\Captcha\CaptchaVerifier;
use App\Shared\Contracts\AffiliateSnapshotPersistence;
use App\Shared\Contracts\SearchHealthProbe;
use App\Shared\Language\LanguageCatalog;
use App\Shared\Location\VisitorCountryResolving;
use App\Shared\Media\ShareCards\ShareCardRenderer;
use App\Shared\Signals\SignalRecorder;
use App\Shared\Time\UserDateTimeFormatting;
use BezhanSalleh\LanguageSwitch\LanguageSwitch;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Support\Assets\Js;
use Filament\Support\Colors\Color;
use Filament\Support\Components\ComponentManager;
use Filament\Support\Components\Contracts\ScopedComponentManager;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Facades\FilamentColor;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController as McpOAuthRegisterController;
use Laravel\Passport\Passport;
use Laravel\Scout\Scout;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use PhpParser\PrettyPrinter;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class AppServiceProvider extends ServiceProvider
{
    protected static bool $languageSwitchConfigured = false;

    /**
     * Filament stores component configuration on its container-scoped manager.
     * Keying the guard by that manager re-registers after a rebuilt container
     * (tests) while a long-lived Octane worker still registers only once.
     */
    protected static ?ScopedComponentManager $mediaUploadConfiguredFor = null;

    protected static bool $filamentColorsRegistered = false;

    protected static bool $publicSlugBindingsRegistered = false;

    /**
     * Route parameters whose bindings must exist before any feature registers routes.
     * The registry itself is resolved lazily inside each binding callback.
     *
     * @var list<string>
     */
    private const array PUBLIC_SLUG_PARAMETERS = ['event', 'institution', 'person', 'venue', 'reference'];

    /**
     * Register any application services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->bind(SearchHealthProbe::class, TypesenseHealthProbe::class);
        $this->app->bind(AffiliateSnapshotPersistence::class, EloquentAffiliateSnapshotPersistence::class);
        $this->app->singleton(
            ShareCardRenderer::class,
            static fn (): ShareCardRenderer => new PangoShareCardRenderer(public_path('fonts/share-cards')),
        );
        $this->app->bind(LanguageOptions::class, EloquentLanguageOptions::class);
        $this->app->bind(AddressCatalog::class, EloquentAddressCatalog::class);
        $this->app->bind(SelectionCatalog::class, SelectionCatalogCache::class);

        $this->app->bind(AuditRecorder::class, EloquentAuditRecorder::class);
        $this->app->bind(LanguageCatalog::class, DatabaseLanguageCatalog::class);
        $this->app->singleton(SignalSchemaRegistry::class);
        $this->app->singleton(RequestExampleRegistry::class);
        $this->app->singleton(McpSurfaceRegistry::class);

        $this->app->bind(SignalRecorder::class, ProductSignalRecorder::class);
        $this->app->scoped(\App\Platform\Mcp\McpAuthenticatedUserResolver::class);
        $this->app->scoped(VisitorCountryResolver::class);
        $this->app->alias(VisitorCountryResolver::class, VisitorCountryResolving::class);
        $this->app->scoped(LocationSlugResolver::class);
        $this->app->scoped(AddressFields::class);
        $this->app->scoped(NavigationBadgeMemo::class);
        $this->app->bind(UserDateTimeFormatting::class, DefaultUserDateTimeFormatter::class);
        $this->app->bind(MediaCollectionSync::class, EloquentMediaCollectionSync::class);
        $this->app->bind(ApiErrorDetailsEnricher::class, AdminValidateOnlyRemediationEnricher::class);
        $this->app->bind(Js::class, ContentVersionedJs::class);

        $this->app->singleton(PrettyPrinter::class, PrettyPrinter\Standard::class);
        $this->app->bind(McpOAuthRegisterController::class, OAuthRegisterController::class);

        $filamentAuditingViews = base_path('vendor/tapp/filament-auditing/resources/views');

        if (is_dir($filamentAuditingViews)) {
            $this->loadViewsFrom($filamentAuditingViews, 'filament-auditing');
        }

        $this->app->bind(
            function ($app): CaptchaVerifier {
                $verifier = $app->make(TurnstileVerifier::class);

                return $verifier->isEnabled()
                    ? $verifier
                    : $app->make(NullCaptchaVerifier::class);
            },
        );

        if ($this->app->runningInConsole()) {
            $this->registerPackageMigrations();
        }
    }

    /**
     * Ensure all installed AIArmada package migrations are loaded.
     *
     * Some packages use spatie/laravel-package-tools runsMigrations() which
     * doesn't reliably register in the test (SQLite) environment. This
     * explicitly loads migrations from every installed package directory.
     */
    private function registerPackageMigrations(): void
    {
        foreach (glob(base_path('vendor/aiarmada/*')) ?: [] as $packagePath) {
            $migrationDir = $packagePath.'/database/migrations';

            if (is_dir($migrationDir)) {
                $this->loadMigrationsFrom($migrationDir);
            }
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->app->make(RequestExampleRegistry::class)->register(new MobileTelemetryRequestExampleContributor);

        Scout::makeSearchableUsing(ReconcileSearchIndexJob::class);
        Scout::removeFromSearchUsing(ReconcileSearchIndexJob::class);

        PassportKeyProvisioner::ensure();

        Passport::authorizationView('mcp.authorize');

        RateLimiter::for('api-auth-login', static fn (Request $request): Limit => Limit::perMinute(5)->by(sprintf('%s|%s|%s', $request->ip(), $request->path(), \App\Shared\Auth\AuthenticationThrottleIdentity::normalize($request->input('login')))));

        RateLimiter::for('api-auth-register', static fn (Request $request): Limit => Limit::perMinute(5)->by(sprintf('%s|%s|%s|%s', $request->ip(), $request->path(), \App\Shared\Auth\AuthenticationThrottleIdentity::normalize($request->input('email')), \App\Shared\Auth\AuthenticationThrottleIdentity::normalize($request->input('phone')))));

        RateLimiter::for('api-auth-social', static fn (Request $request): Limit => Limit::perMinute(5)->by(sprintf('%s|%s', $request->ip(), $request->path())));

        RateLimiter::for('api-auth-password', static fn (Request $request): Limit => Limit::perMinute(5)->by(sprintf('%s|%s|%s', $request->ip(), $request->path(), \App\Shared\Auth\AuthenticationThrottleIdentity::normalize($request->input('email')))));

        // Register custom scripts
        FilamentAsset::register([
            Js::make('close-on-select', __DIR__.'/../../resources/js/filament/close-on-select.js'),
            Js::make('user-timezone', __DIR__.'/../../resources/js/filament/user-timezone.js'),
        ]);

        Select::configureUsing(
            static fn (Select $select): Select => $select->native(false),
            isImportant: true,
        );
        SelectFilter::configureUsing(
            static fn (SelectFilter $filter): SelectFilter => $filter->native(false),
            isImportant: true,
        );
        Table::configureUsing(
            static fn (Table $table): Table => $table->deferFilters(false),
        );

        // Filament rendered outside a panel (public forms) defaults to amber;
        // match the panel brand so every surface shares one palette.
        if (! self::$filamentColorsRegistered) {
            FilamentColor::register([
                'primary' => Color::Emerald,
                'gray' => Color::Slate,
            ]);
            self::$filamentColorsRegistered = true;
        }

        if (! self::$languageSwitchConfigured) {
            LanguageSwitch::configureUsing(function (LanguageSwitch $switch): void {
                $switch->locales(['en', 'ms', 'id', 'ar', 'jv', 'ta', 'zh']);
            });
            self::$languageSwitchConfigured = true;
        }

        if (app()->runningUnitTests() || ! self::$publicSlugBindingsRegistered) {
            $this->registerPublicSlugBindings();

            if (! app()->runningUnitTests()) {
                self::$publicSlugBindingsRegistered = true;
            }
        }

        Gate::policy(FilamentAudit::class, FilamentAuditPolicy::class);
        Gate::policy(AddressArea::class, AddressAreaPolicy::class);
        Gate::policy(AddressCountry::class, AddressCountryPolicy::class);
        Gate::policy(TrackedProperty::class, TrackedPropertyPolicy::class);

        Gate::define('audit', static fn (mixed $user, mixed $resource): bool => $user instanceof User
            && $user->globalRoles()->whereIn('name', ['super_admin', 'admin', 'moderator'])->exists());

        Gate::define('restoreAudit', static fn (mixed $user, mixed $resource): bool => false);

        $componentManager = ComponentManager::resolve();

        if (self::$mediaUploadConfiguredFor !== $componentManager) {
            FileUpload::configureUsing(function (FileUpload $upload): void {
                if (! $upload instanceof SpatieMediaLibraryFileUpload) {
                    $upload->preventFilePathTampering();
                }
            });

            RichEditor::configureUsing(
                static fn (RichEditor $editor): RichEditor => $editor
                    ->preventFileAttachmentPathTampering()
                    ->disableToolbarButtons(['attachFiles']),
            );

            // Configure SpatieMediaLibraryFileUpload to use slug-based filenames globally.
            // This runs after the model is saved so $record always has a slug/name.
            SpatieMediaLibraryFileUpload::configureUsing(function (SpatieMediaLibraryFileUpload $upload): void {
                $maxUploadSizeKb = (int) ceil(((int) config('media-library.max_file_size', 10 * 1024 * 1024)) / 1024);

                $upload
                    ->placeholder(__('filament-forms::components.file_upload.placeholder'))
                    ->maxSize($maxUploadSizeKb)
                    ->maxParallelUploads(2)
                    ->appendFiles()
                    ->customHeaders([
                        'CacheControl' => 'public, max-age=31536000, immutable',
                    ]);

                // The package default uses load('media') for every upload field.
                // A form with several collections then reloads the same relation
                // once per field. Keep the relation request-local and already
                // loaded for the preview URL resolver as well.
                $upload->loadStateFromRelationshipsUsing(
                    static function (SpatieMediaLibraryFileUpload $component, HasMedia $record): void {
                        /** @var Model&HasMedia $record */
                        $record->loadMissing('media');

                        $media = $record->getMedia($component->getCollection() ?? 'default')
                            ->when(
                                $component->hasMediaFilter(),
                                fn (Collection $media) => $component->filterMedia($media),
                            )
                            ->when(
                                ! $component->isMultiple(),
                                fn (Collection $media): Collection => $media->take(1),
                            )
                            ->mapWithKeys(function (Media $media): array {
                                $uuid = $media->getAttributeValue('uuid');

                                return [$uuid => $uuid];
                            })
                            ->toArray();

                        $component->rawState($media);
                    },
                );

                $upload->getUploadedFileNameForStorageUsing(
                    static function (SpatieMediaLibraryFileUpload $component, TemporaryUploadedFile $file): string {
                        $extension = (string) ($file->getClientOriginalExtension() ?: $file->extension());

                        $record = $component->getRecord();

                        return MediaFileNamer::generateStorageFileName($record instanceof Model ? $record : null, $extension);
                    }
                );

                $upload->mediaName(
                    static function (TemporaryUploadedFile $file) use ($upload): string {
                        $record = $upload->getRecord();

                        return MediaFileNamer::resolveDisplayNameFromModel(
                            $record instanceof Model ? $record : null,
                            $upload->getCollection() ?? 'media',
                            $file->getClientOriginalName(),
                        );
                    }
                );

                $upload->customProperties(
                    static fn (TemporaryUploadedFile $file): array => [
                        'collection' => $upload->getCollection() ?? 'default',
                        'original_file_name' => $file->getClientOriginalName(),
                    ]
                );
            });
            self::$mediaUploadConfiguredFor = $componentManager;
        }
    }

    private function registerPublicSlugBindings(): void
    {
        foreach (self::PUBLIC_SLUG_PARAMETERS as $publicSlugParameter) {
            Route::bind($publicSlugParameter, function (mixed $value) use ($publicSlugParameter) {
                if (! is_string($value) || trim($value) === '') {
                    throw new ModelNotFoundException;
                }

                $value = trim($value);
                $resource = app(PublicSlugRegistry::class)->resourceForParameter($publicSlugParameter);

                // A current canonical slug is already resolved by this model
                // lookup. Reuse that hydrated model for route binding instead
                // of resolving it to a scalar ID and querying it again.
                if ($resource instanceof PublicSlugResource) {
                    $prototype = new $resource->modelClass;
                    $currentModel = app(SlugOrUuidResolver::class)->first(
                        $prototype->newQuery(),
                        $prototype->qualifyColumn('slug'),
                        $value,
                    );

                    if ($currentModel instanceof Model) {
                        request()->attributes->set("public_slug_resolution.{$publicSlugParameter}", [
                            'model' => $currentModel,
                            'redirect_to' => null,
                            'slug_redirect_id' => null,
                        ]);

                        return $currentModel;
                    }
                }

                // Only unresolved identifiers need the SlugRedirects lookup.
                $resolved = app(PublicSlugLookup::class)->resolve($publicSlugParameter, $value);
                $resource = app(PublicSlugRegistry::class)->resourceForType($resolved->modelType);

                if (! $resource instanceof PublicSlugResource) {
                    throw new ModelNotFoundException;
                }

                $model = $resource->modelClass::query()->findOrFail($resolved->modelId);

                request()->attributes->set("public_slug_resolution.{$publicSlugParameter}", [
                    'model' => $model,
                    'redirect_to' => $resolved->redirectTo,
                    'slug_redirect_id' => $resolved->slugRedirectId,
                ]);

                return $model;
            });
        }

        if ($this->app->runningUnitTests()) {
            ParallelTesting::setUpProcess(function (int $token): void {
                if (config('database.default') !== 'pgsql') {
                    return;
                }

                $database = "test_test_{$token}";

                config()->set('database.connections.pgsql.database', $database);
                DB::purge('pgsql');
                DB::reconnect('pgsql');
            });
        }
    }
}
