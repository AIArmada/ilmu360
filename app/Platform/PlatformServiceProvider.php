<?php

declare(strict_types=1);

namespace App\Platform;

use AIArmada\Addressing\Contracts\AddressAssignmentWriter;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Addressable;
use AIArmada\Addressing\Features\Geography\Api\GeographyReferenceMaintenance;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaRelationship;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\City;
use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\CommerceSupport\Features\ReferenceData\Models\Language as CommerceLanguage;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use AIArmada\Contacting\Features\SocialProfiles\Models\SocialProfile;
use AIArmada\Customers\Models\Customer;
use AIArmada\Events\Features\Catalog\Models\Event as PackageEvent;
use AIArmada\Events\Features\Catalog\Models\EventAccessPolicy;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationParticipant;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Inventory\Features\Reservations\Models\InventoryAllocation;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Stock\Models\InventoryMovement;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Orders\Models\OrderNote;
use AIArmada\Orders\Models\OrderPayment;
use AIArmada\Orders\Models\OrderRefund;
use AIArmada\Organizations\Models\Organization;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use App\Features\Discovery\EntryPoints\Console\ProcessDiscoveryProjectionOutboxCommand;
use App\Models\User;
use App\Platform\Addressing\EffectsAwareAssignmentWriter;
use App\Platform\Addressing\EffectsAwareGeographyMaintenance;
use App\Platform\Addressing\Observers\AddressableObserver;
use App\Platform\Addressing\Observers\AddressAreaObserver;
use App\Platform\Addressing\Observers\AddressAreaRelationshipObserver;
use App\Platform\Addressing\Observers\AddressCatalogObserver;
use App\Platform\Addressing\Observers\AddressCountryObserver;
use App\Platform\Addressing\Observers\AddressObserver;
use App\Platform\Cache\Commands\BustDiscoveryCacheCommand;
use App\Platform\Cache\Commands\DiscoveryCacheStatusCommand;
use App\Platform\Cache\ManagedDiscoveryCache;
use App\Platform\Console\CacheCommand;
use App\Platform\Console\ClearCommand;
use App\Platform\Language\Models\Language;
use App\Platform\Language\Observers\LanguageObserver;
use App\Platform\Media\AuditedMediaObserver;
use App\Platform\Routing\PublicSlugRegistry;
use App\Platform\Search\CachedSearchHealthCheck;
use App\Platform\Search\Commands\RefreshSearchHealthCommand;
use App\Platform\Search\Commands\VerifyDiscoveryDatabaseCommand;
use App\Platform\Search\ScoutSearchEngineResolver;
use App\Shared\Cache\DiscoveryCache;
use App\Shared\Contracts\SearchEngineResolver;
use App\Shared\Contracts\SearchHealthCheck;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

final class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(DiscoveryCache::class, ManagedDiscoveryCache::class);
        $this->app->bind(SearchHealthCheck::class, CachedSearchHealthCheck::class);
        $this->app->bind(SearchEngineResolver::class, ScoutSearchEngineResolver::class);
        $this->app->singleton(PublicSlugRegistry::class, static fn (): PublicSlugRegistry => new PublicSlugRegistry([]));

        $catalog = FeatureCatalog::load($this->app->basePath());

        $this->app->singleton(
            ExtensionRegistry::class,
            fn ($app): ExtensionRegistry => new ExtensionRegistry($app, $catalog['extensions']),
        );

        foreach (array_keys($catalog['features']) as $feature) {
            $provider = "App\\Features\\{$feature}\\FeatureServiceProvider";
            if (! is_subclass_of($provider, FeatureModule::class)) {
                throw new RuntimeException("{$provider} must extend ".FeatureModule::class.'.');
            }

            $this->app->register($provider);
        }
    }

    public function boot(): void
    {
        // Canonical package and root morph types are infrastructure-owned.
        Relation::morphMap([
            'address' => Address::class,
            'contact' => ContactMethod::class,
            'customer' => Customer::class,
            'user' => User::class,
            'package_event' => PackageEvent::class,
            'event_access_policy' => EventAccessPolicy::class,
            'event_location' => EventLocation::class,
            'event_occurrence' => EventOccurrence::class,
            'event_session' => EventSession::class,
            'checkout_session' => CheckoutSession::class,
            'order' => Order::class,
            'order_item' => OrderItem::class,
            'order_note' => OrderNote::class,
            'order_payment' => OrderPayment::class,
            'order_refund' => OrderRefund::class,
            'event_registration_participant' => EventRegistrationParticipant::class,
            'social_media' => SocialProfile::class,
            'organization' => Organization::class,
            'inventory_location' => InventoryLocation::class,
            'inventory_level' => InventoryLevel::class,
            'inventory_allocation' => InventoryAllocation::class,
            'inventory_movement' => InventoryMovement::class,
            'ticket_type' => TicketType::class,
        ]);

        Relation::morphMap([
            'language' => Language::class,
        ]);

        Media::created(static fn (Media $media) => app(AuditedMediaObserver::class)->auditCreated($media));
        Media::updated(static fn (Media $media) => app(AuditedMediaObserver::class)->auditUpdated($media));
        Media::deleted(static fn (Media $media) => app(AuditedMediaObserver::class)->auditDeleted($media));

        Address::observe(AddressObserver::class);
        AddressArea::observe(AddressAreaObserver::class);
        AddressAreaRelationship::observe(AddressAreaRelationshipObserver::class);
        Addressable::observe(AddressableObserver::class);
        Addressable::deleting(static function (Addressable $addressable): void {
            $addressable->loadMissing('address');
        });
        $this->app->extend(AddressAssignmentWriter::class, static fn (AddressAssignmentWriter $writer, Container $app): AddressAssignmentWriter => new EffectsAwareAssignmentWriter($writer, $app));
        $this->app->extend(GeographyReferenceMaintenance::class, static fn (GeographyReferenceMaintenance $maintenance, Container $app): GeographyReferenceMaintenance => new EffectsAwareGeographyMaintenance($maintenance, $app));
        AddressCountry::observe(AddressCountryObserver::class);
        City::observe(AddressCatalogObserver::class);
        State::observe(AddressCatalogObserver::class);
        Language::observe(LanguageObserver::class);
        CommerceLanguage::observe(LanguageObserver::class);

        $isProduction = $this->app->isProduction();

        Model::shouldBeStrict(! $isProduction);
        DB::prohibitDestructiveCommands($isProduction);
        Date::use(CarbonImmutable::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                CacheCommand::class,
                ClearCommand::class,
                BustDiscoveryCacheCommand::class,
                DiscoveryCacheStatusCommand::class,
                RefreshSearchHealthCommand::class,
                VerifyDiscoveryDatabaseCommand::class,
                ProcessDiscoveryProjectionOutboxCommand::class,
            ]);
            $this->optimizes(optimize: 'platform:cache', clear: 'platform:clear', key: 'platform');
        }
    }
}
