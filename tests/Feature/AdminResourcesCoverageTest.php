<?php

use AIArmada\Events\Features\Catalog\Models\EventTemplate;
use AIArmada\FilamentEvents\Resources\EventTemplateResource;
use AIArmada\FilamentEvents\Resources\EventTemplateResource\Pages\CreateEventTemplate;
use App\Features\Ai\EntryPoints\Filament\Resources\AiModelPricings\AiModelPricingResource;
use App\Features\Ai\EntryPoints\Filament\Resources\AiUsageLogs\AiUsageLogResource;
use App\Features\Contributions\EntryPoints\Filament\Resources\ContributionRequests\ContributionRequestResource;
use App\Features\DonationChannels\EntryPoints\Filament\Resources\DonationChannels\DonationChannelResource;
use App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource;
use App\Features\Events\EntryPoints\Filament\Resources\Events\RelationManagers\EventsRelationManager as PersonEventsRelationManager;
use App\Features\Events\EntryPoints\Filament\Resources\Events\RelationManagers\EventsRelationManager as ReferenceEventsRelationManager;
use App\Features\Events\EntryPoints\Filament\Resources\Events\RelationManagers\EventsRelationManager as SeriesEventsRelationManager;
use App\Features\Events\EntryPoints\Filament\Resources\Series\SeriesResource;
use App\Features\Inspirations\EntryPoints\Filament\Resources\Inspirations\InspirationResource;
use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\InstitutionResource;
use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\RelationManagers\DonationChannelsRelationManager as InstitutionDonationChannelsRelationManager;
use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\RelationManagers\MemberInvitationsRelationManager as InstitutionMemberInvitationsRelationManager;
use App\Features\Membership\EntryPoints\Filament\Resources\MembershipApplications\MembershipApplicationResource;
use App\Features\Persons\EntryPoints\Filament\Resources\Persons\PersonResource;
use App\Features\Persons\EntryPoints\Filament\Resources\Persons\RelationManagers\FollowersRelationManager as PersonFollowersRelationManager;
use App\Features\Persons\EntryPoints\Filament\Resources\Persons\RelationManagers\InstitutionsRelationManager as PersonInstitutionsRelationManager;
use App\Features\Persons\EntryPoints\Filament\Resources\Persons\RelationManagers\MemberInvitationsRelationManager as PersonMemberInvitationsRelationManager;
use App\Features\Places\Api\Enums\VenueType;
use App\Features\Places\EntryPoints\Filament\Resources\Spaces\SpaceResource;
use App\Features\Places\EntryPoints\Filament\Resources\Venues\VenueResource;
use App\Features\References\EntryPoints\Filament\Resources\References\ReferenceResource;
use App\Features\References\EntryPoints\Filament\Resources\References\RelationManagers\MemberInvitationsRelationManager as ReferenceMemberInvitationsRelationManager;
use App\Features\References\EntryPoints\Filament\Resources\References\RelationManagers\MembersRelationManager as ReferenceMembersRelationManager;
use App\Features\Reports\EntryPoints\Filament\Resources\Reports\ReportResource;
use App\Models\User;
use App\Platform\Admin\FilamentResourceRegistry;
use App\Providers\Filament\AdminPanelProvider;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Livewire\Livewire;

it('allows super admin to access all core admin resource index pages', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $resources = [
        EventResource::class,
        EventTemplateResource::class,
        InstitutionResource::class,
        PersonResource::class,
        VenueResource::class,
        SeriesResource::class,
        ReferenceResource::class,
        DonationChannelResource::class,
        ContributionRequestResource::class,
        MembershipApplicationResource::class,
        ReportResource::class,
        SpaceResource::class,
        AiUsageLogResource::class,
        AiModelPricingResource::class,
        InspirationResource::class,
    ];

    foreach ($resources as $resource) {
        $this->actingAs($administrator)
            ->get($resource::getUrl('index'))
            ->assertSuccessful();
    }
});

it('merges feature-registered resources into the admin panel without duplicating discovered resources', function () {
    app(FilamentResourceRegistry::class)->register(PersonResource::class);

    $resources = new AdminPanelProvider(app())->panel(new Panel)->getResources();

    expect($resources)->toContain(PersonResource::class)
        ->and(array_count_values($resources)[PersonResource::class])->toBe(1);
});

it('registers and can create commerce event templates in both panels', function () {
    expect(Filament::getPanel('admin')->getResources())->toContain(EventTemplateResource::class)
        ->and(Filament::getPanel('ahli')->getResources())->toContain(EventTemplateResource::class)
        ->and(config('filament-events.resources.enabled.event_template'))->toBeTrue()
        ->and(EventTemplateResource::getPages())->toHaveKeys(['index', 'create', 'view', 'edit']);

    $administrator = User::factory()->create();

    Livewire::actingAs($administrator)
        ->test(CreateEventTemplate::class)
        ->fillForm([
            'name' => 'Weekly Study Template',
            'code' => 'weekly-study',
            'template_type' => 'event',
            'status' => 'draft',
            'visibility' => 'private',
        ])
        ->call('create')
        ->assertHasNoErrors();

    expect(EventTemplate::query()->where('code', 'weekly-study')->value('payload'))->toBe([]);
});

it('registers expected relation managers on core admin resources', function () {
    expect(SeriesResource::getRelations())->toContain(SeriesEventsRelationManager::class)
        ->and(PersonResource::getRelations())->toContain(PersonEventsRelationManager::class)
        ->and(PersonResource::getRelations())->toContain(PersonFollowersRelationManager::class)
        ->and(PersonResource::getRelations())->toContain(PersonMemberInvitationsRelationManager::class)
        ->and(ReferenceResource::getRelations())->toContain(ReferenceEventsRelationManager::class)
        ->and(ReferenceResource::getRelations())->toContain(ReferenceMembersRelationManager::class)
        ->and(ReferenceResource::getRelations())->toContain(ReferenceMemberInvitationsRelationManager::class)
        ->and(InstitutionResource::getRelations())->toContain(InstitutionDonationChannelsRelationManager::class)
        ->and(InstitutionResource::getRelations())->toContain(InstitutionMemberInvitationsRelationManager::class);
});

it('uses the app venue lifecycle and type options in the admin venue table', function () {
    /** @var HasTable $livewire */
    $livewire = Mockery::mock(HasTable::class);
    $table = VenueResource::table(Table::make($livewire));
    $status = $table->getColumn('status');

    if (! $status instanceof TextColumn) {
        throw new RuntimeException('Expected a venue status column.');
    }

    expect($status->getColor('verified'))->toBe('success')
        ->and($status->getColor('pending'))->toBe('warning')
        ->and($status->getColor('rejected'))->toBe('danger')
        ->and($status->getColor('inactive'))->toBe('gray');

    $filters = $table->getFilters();
    $statusFilter = $filters['status'] ?? null;
    $typeFilter = $filters['venue_type'] ?? null;

    if (! $statusFilter instanceof SelectFilter || ! $typeFilter instanceof SelectFilter) {
        throw new RuntimeException('Expected venue status and type select filters.');
    }

    expect($statusFilter->getOptions())->toBe([
        'pending' => 'Pending',
        'verified' => 'Verified',
        'rejected' => 'Rejected',
        'inactive' => 'Inactive',
    ])->and($typeFilter->getOptions())->toBe(
        collect(VenueType::cases())
            ->mapWithKeys(fn (VenueType $type): array => [$type->value => $type->getLabel()])
            ->all(),
    );
});

it('configures the person institution relation manager with the app inverse relation name', function () {
    $property = new ReflectionProperty(PersonInstitutionsRelationManager::class, 'inverseRelationship');

    expect($property->getValue())->toBe('persons');
});
