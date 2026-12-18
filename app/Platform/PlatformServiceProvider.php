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
use App\Features\Ai\FeatureServiceProvider as AiFeatureServiceProvider;
use App\Features\Communications\FeatureServiceProvider as CommunicationsFeatureServiceProvider;
use App\Features\Community\FeatureServiceProvider as CommunityFeatureServiceProvider;
use App\Features\Contributions\FeatureServiceProvider as ContributionsFeatureServiceProvider;
use App\Features\Discovery\FeatureServiceProvider as DiscoveryFeatureServiceProvider;
use App\Features\DonationChannels\FeatureServiceProvider as DonationChannelsFeatureServiceProvider;
use App\Features\Engagement\FeatureServiceProvider as EngagementFeatureServiceProvider;
use App\Features\Events\Extensions\EventMemberSubjectReader;
use App\Features\Events\FeatureServiceProvider as EventsFeatureServiceProvider;
use App\Features\Feedback\FeatureServiceProvider as FeedbackFeatureServiceProvider;
use App\Features\GitHubIssues\FeatureServiceProvider as GitHubIssuesFeatureServiceProvider;
use App\Features\Identity\FeatureServiceProvider as IdentityFeatureServiceProvider;
use App\Features\Inspirations\FeatureServiceProvider as InspirationsFeatureServiceProvider;
use App\Features\Institutions\Extensions\InstitutionMemberSubjectReader;
use App\Features\Institutions\FeatureServiceProvider as InstitutionsFeatureServiceProvider;
use App\Features\Mcp\FeatureServiceProvider as McpFeatureServiceProvider;
use App\Features\Membership\FeatureServiceProvider as MembershipFeatureServiceProvider;
use App\Features\Moderation\FeatureServiceProvider as ModerationFeatureServiceProvider;
use App\Features\Organizations\Extensions\OrganizationDonationOwnerCountry;
use App\Features\Organizations\Extensions\OrganizationMemberSubjectReader;
use App\Features\Organizations\FeatureServiceProvider as OrganizationsFeatureServiceProvider;
use App\Features\Persons\Extensions\PersonMemberSubjectReader;
use App\Features\Persons\FeatureServiceProvider as PersonsFeatureServiceProvider;
use App\Features\Places\FeatureServiceProvider as PlacesFeatureServiceProvider;
use App\Features\Prayer\FeatureServiceProvider as PrayerFeatureServiceProvider;
use App\Features\References\Extensions\ReferenceMemberSubjectReader;
use App\Features\References\FeatureServiceProvider as ReferencesFeatureServiceProvider;
use App\Features\Referrals\FeatureServiceProvider as ReferralsFeatureServiceProvider;
use App\Features\Registration\FeatureServiceProvider as RegistrationFeatureServiceProvider;
use App\Features\Reports\FeatureServiceProvider as ReportsFeatureServiceProvider;
use App\Features\Rewards\FeatureServiceProvider as RewardsFeatureServiceProvider;
use App\Features\SavedSearches\FeatureServiceProvider as SavedSearchesFeatureServiceProvider;
use App\Features\ShareTracking\FeatureServiceProvider as ShareTrackingFeatureServiceProvider;
use App\Features\SlugRedirects\FeatureServiceProvider as SlugRedirectsFeatureServiceProvider;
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
use App\Platform\Language\Models\Language;
use App\Platform\Language\Observers\LanguageObserver;
use App\Platform\Media\AuditedMediaObserver;
use App\Platform\Routing\PublicSlugRegistry;
use App\Platform\Search\CachedSearchHealthCheck;
use App\Platform\Search\Commands\EnqueueDiscoverySearchIndexCommand;
use App\Platform\Search\Commands\ProcessDiscoverySearchOutboxCommand;
use App\Platform\Search\Commands\RebuildDiscoverySearchIndexCommand;
use App\Platform\Search\Commands\RefreshSearchHealthCommand;
use App\Platform\Search\Commands\ReplayDiscoverySearchOutboxCommand;
use App\Platform\Search\Commands\RollbackDiscoverySearchIndexCommand;
use App\Platform\Search\Commands\VerifyDiscoveryDatabaseCommand;
use App\Platform\Search\ScoutSearchEngineResolver;
use App\Platform\Search\Typesense\DiscoverySearchOutboxObserver;
use App\Platform\Search\Typesense\DiscoveryTypesenseClient;
use App\Platform\Search\Typesense\TypesenseDiscoveryClient;
use App\Shared\Cache\DiscoveryCache;
use App\Shared\Contracts\SearchEngineResolver;
use App\Shared\Contracts\SearchHealthCheck;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

final class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(DiscoveryCache::class, ManagedDiscoveryCache::class);
        $this->app->bind(DiscoveryTypesenseClient::class, static fn (): DiscoveryTypesenseClient => TypesenseDiscoveryClient::forPurpose('indexing'));
        $this->app->bind(SearchHealthCheck::class, CachedSearchHealthCheck::class);
        $this->app->bind(SearchEngineResolver::class, ScoutSearchEngineResolver::class);
        $this->app->singleton(PublicSlugRegistry::class, static fn (): PublicSlugRegistry => new PublicSlugRegistry([]));

        $this->app->singleton(
            ExtensionRegistry::class,
            fn ($app): ExtensionRegistry => new ExtensionRegistry($app, [
                'donation-channel.owner-country' => [
                    OrganizationDonationOwnerCountry::class,
                ],
                'membership.subject-records' => [
                    EventMemberSubjectReader::class,
                    InstitutionMemberSubjectReader::class,
                    OrganizationMemberSubjectReader::class,
                    PersonMemberSubjectReader::class,
                    ReferenceMemberSubjectReader::class,
                ],
            ]),
        );

        foreach ([
            AiFeatureServiceProvider::class,
            CommunicationsFeatureServiceProvider::class,
            CommunityFeatureServiceProvider::class,
            ContributionsFeatureServiceProvider::class,
            DiscoveryFeatureServiceProvider::class,
            DonationChannelsFeatureServiceProvider::class,
            EngagementFeatureServiceProvider::class,
            EventsFeatureServiceProvider::class,
            FeedbackFeatureServiceProvider::class,
            GitHubIssuesFeatureServiceProvider::class,
            IdentityFeatureServiceProvider::class,
            InspirationsFeatureServiceProvider::class,
            InstitutionsFeatureServiceProvider::class,
            McpFeatureServiceProvider::class,
            MembershipFeatureServiceProvider::class,
            ModerationFeatureServiceProvider::class,
            OrganizationsFeatureServiceProvider::class,
            PersonsFeatureServiceProvider::class,
            PlacesFeatureServiceProvider::class,
            PrayerFeatureServiceProvider::class,
            ReferencesFeatureServiceProvider::class,
            ReferralsFeatureServiceProvider::class,
            RegistrationFeatureServiceProvider::class,
            ReportsFeatureServiceProvider::class,
            RewardsFeatureServiceProvider::class,
            SavedSearchesFeatureServiceProvider::class,
            ShareTrackingFeatureServiceProvider::class,
            SlugRedirectsFeatureServiceProvider::class,
        ] as $provider) {
            $this->app->register($provider);
        }
    }

    public function boot(): void
    {
        if (config('discovery.typesense.outbox_enabled')) {
            Event::listen(\Illuminate\Database\Events\ConnectionEstablished::class, static function (\Illuminate\Database\Events\ConnectionEstablished $event): void {
                $event->connection->statement("SET ilmu360.discovery_capture = 'on'");
            });

            $this->app->make(\Laravel\Scout\EngineManager::class)->extend('typesense', fn (): \Laravel\Scout\Engines\TypesenseEngine => new \Laravel\Scout\Engines\TypesenseEngine(
                TypesenseDiscoveryClient::forPurpose('search')->client(),
                config('scout.typesense.max_total_results', 1000),
                config('scout.typesense'),
            ));
        }

        if (! $this->app->environment('testing')) {
            ManagedDiscoveryCache::assertValidGenerationConfiguration();
        }

        Event::listen(TransactionCommitting::class, static function (TransactionCommitting $event): void {
            app(ManagedDiscoveryCache::class)->flushTransactionalGenerations($event->connection);
        });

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

        $discoverySearchObserver = app(DiscoverySearchOutboxObserver::class);
        Address::saved(static fn (Model $model) => $discoverySearchObserver->handleAddress($model));
        Address::deleted(static fn (Model $model) => $discoverySearchObserver->handleAddress($model));
        Addressable::saved(static fn (Model $model) => $discoverySearchObserver->handleAddressable($model));
        Addressable::deleted(static fn (Model $model) => $discoverySearchObserver->handleAddressable($model));

        $isProduction = $this->app->isProduction();

        Model::shouldBeStrict(! $isProduction);
        DB::prohibitDestructiveCommands($isProduction);
        Date::use(CarbonImmutable::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                BustDiscoveryCacheCommand::class,
                DiscoveryCacheStatusCommand::class,
                EnqueueDiscoverySearchIndexCommand::class,
                ProcessDiscoverySearchOutboxCommand::class,
                RebuildDiscoverySearchIndexCommand::class,
                RefreshSearchHealthCommand::class,
                ReplayDiscoverySearchOutboxCommand::class,
                RollbackDiscoverySearchIndexCommand::class,
                VerifyDiscoveryDatabaseCommand::class,
            ]);
        }
    }
}
