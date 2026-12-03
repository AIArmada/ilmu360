<?php

use AIArmada\Communications\Enums\NotificationFamily;
use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\Api\EventScheduleReads;
use App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Identity\EntryPoints\Livewire\Pages\Dashboard\UserDashboard;
use App\Features\Institutions\EntryPoints\Livewire\Pages\InstitutionDashboard;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Membership\Services\MemberRoleCatalog;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Space;
use App\Features\References\Models\Reference;
use App\Features\Registration\Models\EventCheckin;
use App\Features\Registration\Models\Registration;
use App\Features\SavedSearches\Models\SavedSearch;
use App\Models\User;
use Filament\Tables\Enums\PaginationMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('requires authentication for user and institution dashboards', function () {
    expect(route('dashboard'))->toEndWith('/dashboard')
        ->and(route('account-settings'))->toEndWith('/tetapan')
        ->and(route('dashboard.institutions'))->toEndWith('/dashboard/institusi')
        ->and(route('dashboard.institutions.events'))->toEndWith('/dashboard/institusi/senarai-majlis')
        ->and(route('dashboard.institutions.submit-event'))->toEndWith('/dashboard/institusi/tambah-majlis');

    $this->get('/dashboard')->assertRedirect(route('login'));
    $this->get('/notifications')->assertRedirect(route('login'));
    $this->get('/tetapan')->assertRedirect(route('login'));
    $this->get('/dashboard/institusi')->assertRedirect(route('login'));
    $this->get('/dashboard/institusi/senarai-majlis')->assertRedirect(route('login'));
    $this->get('/dashboard/institusi/tambah-majlis')->assertRedirect(route('login'));
    $this->get(route('dashboard.events.create-advanced'))->assertRedirect(route('login'));
});

it('renders the reference-inspired user dashboard with a real saved search panel', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $institution = Institution::factory()->create(['name' => 'Masjid Al-Hidayah']);
    $otherInstitution = Institution::factory()->create(['name' => 'Masjid Al-Furqan']);

    $institution->members()->attach($user->id);

    $savedEvent = Event::factory()->for($otherUser, 'owner')->for($institution)->create([
        'title' => 'Saved Dashboard Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(2),
    ]);

    $goingEvent = Event::factory()->for($otherUser, 'owner')->for($institution)->create([
        'title' => 'Going Dashboard Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(4),
    ]);

    $registeredEvent = Event::factory()->for($otherUser, 'owner')->for($institution)->create([
        'title' => 'Registered Dashboard Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(5),
    ]);

    $submittedEvent = Event::factory()->for($user, 'owner')->for($institution)->create([
        'title' => 'Submitted Dashboard Event',
        'status' => 'pending',
        'visibility' => 'public',
        'starts_at' => now()->addDays(6),
    ]);

    EventSubmission::factory()->for($submittedEvent)->for($user, 'submitter')->create();

    $checkedInEvent = Event::factory()->for($otherUser, 'owner')->for($institution)->create([
        'title' => 'Checked In Dashboard Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->subDays(1),
    ]);

    $managedOnlyEvent = Event::factory()->for($otherUser, 'owner')->for($institution)->create([
        'title' => 'Institution Managed Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(8),
    ]);

    Event::factory()->for($otherUser, 'owner')->for($otherInstitution)->create([
        'title' => 'External Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(9),
    ]);

    Registration::factory()->for($registeredEvent)->forRegistrant($user)->create([
        'status' => 'confirmed',
    ]);

    app(ManageInteractionsAction::class)->bookmark($user, $savedEvent);
    $user->responses()->create([
        'respondable_type' => $goingEvent->getMorphClass(),
        'respondable_id' => $goingEvent->id,
        'response_type' => 'going',
        'status' => 'active',
        'visibility' => 'public',
        'responded_at' => now(),
    ]);

    EventCheckin::factory()->for($checkedInEvent)->for($user)->create([
        'checked_in_at' => now()->subDay(),
    ]);

    SavedSearch::factory()->for($user)->create([
        'name' => 'Kuliah KL Daily',
    ]);

    SavedSearch::factory()->for($otherUser)->create([
        'name' => 'Other User Search',
    ]);

    createTestRecord(NotificationInbox::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->getKey(),
        'family' => NotificationFamily::EventUpdate->value,
        'priority' => 'normal',
        'trigger' => 'event_updated',
        'title' => 'Reminder majlis akan datang',
        'body' => 'Kuliah Maghrib bermula dalam 2 jam lagi.',
        'data' => [
            'action_url' => route('events.show', $goingEvent),
            'entity_type' => null,
            'entity_id' => null,
        ],
        'read_at' => null,
    ]);

    $response = $this->withSession(['locale' => 'en'])
        ->actingAs($user)
        ->get('/dashboard');

    $response->assertOk()
        ->assertSee('Dashboard')
        ->assertDontSee('data-testid="dashboard-hero-shell"', false)
        ->assertDontSee('My Events')
        ->assertDontSee('Latest Notifications')
        ->assertDontSee('Quick Actions')
        ->assertDontSee('Recommended for you')
        ->assertSee('Home')
        ->assertSee('Workspaces')
        ->assertSee('Account')
        ->assertSee('My Dashboard')
        ->assertDontSee('Inbox')
        ->assertSee('Contributions')
        ->assertDontSee('Planner menu')
        ->assertDontSee('Overview Calendar')
        ->assertDontSee('Upcoming Agenda')
        ->assertDontSee('What needs your attention next')
        ->assertDontSee('Submitted Events')
        ->assertDontSee('Recent Check-ins')
        ->assertDontSee('Submitted + Check-ins')
        ->assertDontSee('Going + Registered')
        ->assertDontSee('Saved Dashboard Event')
        ->assertDontSee('Going Dashboard Event')
        ->assertSee('Kuliah KL Daily')
        ->assertDontSee('Reminder majlis akan datang')
        ->assertDontSee('Find nearby events')
        ->assertDontSee('My Contribution')
        ->assertDontSee('Checked In Dashboard Event')
        ->assertDontSee('My Saved Searches')
        ->assertDontSee('Notification Preferences');

    $html = (string) $response->getContent();

    $response->assertDontSee(__('Sebarkan ilmu, luaskan manfaat.'))
        ->assertDontSee(__('Jemput Sekarang'));

    $response->assertDontSee('id="majlis-saya"', false);

    $response->assertDontSee('Other User Search');
    $response->assertDontSee('x-show="cell.entries.length > 0"', false);
    $response->assertDontSee("entry.role_badges.map(badge => badge.label).join(' • ')", false);
    $response->assertDontSee('bg-emerald-50/80', false);
    $response->assertDontSee('absolute inset-y-0 right-0 hidden w-1/2', false);

    expect($html)
        ->toContain(e(route('events.index', ['saved_only' => 1, 'filters_panel' => 'closed'])))
        ->toContain(e(route('events.index', ['going_only' => 1, 'filters_panel' => 'closed'])))
        ->toContain(route('institutions.index', ['followed_only' => 1]))
        ->toContain(route('persons.index', ['followed_only' => 1]))
        ->toContain(route('references.index', ['followed_only' => 1]))
        ->toContain(route('dakwah'));
});

it('shows followed-entity stats without the follow category cards on the dashboard', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $institution = Institution::factory()->create(['name' => 'Masjid Al-Hidayah']);
    $followedInstitution = Institution::factory()->create(['name' => 'Masjid Al-Makmur']);

    $savedEvent = Event::factory()->for($otherUser, 'owner')->for($institution)->create([
        'title' => 'Sidebar Saved Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(2),
    ]);

    $goingEvent = Event::factory()->for($otherUser, 'owner')->for($institution)->create([
        'title' => 'Sidebar Going Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(4),
    ]);

    $person = Person::factory()->create([
        'name' => 'Menu Person',
    ]);

    $reference = Reference::factory()->create([
        'title' => 'Menu Reference',
    ]);

    app(ManageInteractionsAction::class)->bookmark($user, $savedEvent);
    $user->responses()->create([
        'respondable_type' => $goingEvent->getMorphClass(),
        'respondable_id' => $goingEvent->id,
        'response_type' => 'going',
        'status' => 'active',
        'visibility' => 'public',
        'responded_at' => now(),
    ]);
    $user->follow($person);
    $user->follow($reference);
    $user->follow($followedInstitution);

    $response = $this->withSession(['locale' => 'en'])
        ->actingAs($user)
        ->get('/dashboard');

    $response->assertOk()
        ->assertDontSee('Planner menu')
        ->assertDontSee('planner-calendar', false)
        ->assertDontSee('id="ikuti"', false)
        ->assertDontSee('data-testid="dashboard-follow-institution-covers"', false)
        ->assertDontSee('My Events')
        ->assertSee('Institution')
        ->assertSee('Speakers')
        ->assertSee('Saved')
        ->assertSee('Going')
        ->assertDontSee('Sidebar Saved Event')
        ->assertDontSee('Sidebar Going Event');

    $this->withSession(['locale' => 'ms'])
        ->actingAs($user)
        ->get('/dashboard')
        ->assertOk()
        ->assertDontSee('Masjid dan surau yang saya ikuti')
        ->assertDontSee('Kitab dan bahan bacaan yang saya ikuti')
        ->assertSee('Penceramah Diikuti')
        ->assertSee('Institusi Diikuti');
});

it('loads dashboard follow identifiers for all subject types in one query', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $person = Person::factory()->create();
    $reference = Reference::factory()->create();
    $user->follow($institution);
    $user->follow($person);
    $user->follow($reference);
    $this->actingAs($user);

    $dashboard = new UserDashboard;
    $table = (new Follow)->getTable();
    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        expect($dashboard->followingInstitutions()->pluck('id')->all())->toBe([(string) $institution->getKey()])
            ->and($dashboard->followingPersons()->pluck('id')->all())->toBe([(string) $person->getKey()])
            ->and($dashboard->followingReferences()->pluck('id')->all())->toBe([(string) $reference->getKey()]);

        $queries = collect(DB::getQueryLog())->filter(static fn (array $entry): bool => str_contains((string) $entry['query'], 'from "'.$table.'"') && str_contains((string) $entry['query'], '"follower_id"'));

        expect($queries)->toHaveCount(1);
    } finally {
        DB::disableQueryLog();
    }
});

it('does not render the follow category cards on the dashboard', function () {
    $user = User::factory()->create();

    $institution = Institution::factory()->create(['name' => 'Masjid Ikuti Utama']);
    $reference = Reference::factory()->create(['title' => 'Rujukan Dashboard Visual']);

    $user->follow($institution);
    $user->follow($reference);

    SavedSearch::factory()->for($user)->create([
        'name' => 'Kuliah Subuh KL',
    ]);

    $this->withSession(['locale' => 'en'])
        ->actingAs($user)
        ->get('/dashboard')
        ->assertOk()
        ->assertDontSee('data-testid="dashboard-follow-institution-covers"', false)
        ->assertDontSee('data-testid="dashboard-follow-reference-stack"', false)
        ->assertDontSee('data-testid="dashboard-follow-search-preview"', false);
});

it('renders a valid event management link on the user dashboard for manageable events', function () {
    $user = User::factory()->create();

    $event = Event::factory()->for($user, 'owner')->create([
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(3),
    ]);

    $expectedManagementUrl = EventResource::getUrl('view', ['record' => $event], panel: 'ahli');

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('dashboard.events.schedule')
        ->assertDontSee($expectedManagementUrl, false);
});

it('does not show a featured next event on the dashboard', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();

    $event = Event::factory()->for($institution)->create([
        'title' => 'Single Upcoming Planner Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(2),
    ]);

    $user->responses()->create([
        'respondable_type' => $event->getMorphClass(),
        'respondable_id' => $event->id,
        'response_type' => 'going',
        'status' => 'active',
        'visibility' => 'public',
        'responded_at' => now(),
    ]);

    $response = $this->withSession(['locale' => 'en'])
        ->actingAs($user)
        ->get('/dashboard');

    $response->assertOk()
        ->assertDontSee('Single Upcoming Planner Event')
        ->assertDontSee('Your next event is already featured above.')
        ->assertDontSee('No events are on your immediate agenda.');
});

it('renders the redesigned dashboard in Malay with reference-inspired sections', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $otherUser = User::factory()->create();

    $institution->members()->attach($user->id);

    $goingEvent = Event::factory()->for($otherUser, 'owner')->for($institution)->create([
        'title' => 'Majlis Akan Hadir',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(2),
    ]);

    $submittedEvent = Event::factory()->for($user, 'owner')->for($institution)->create([
        'title' => 'Majlis Dihantar Sendiri',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(3),
    ]);

    $user->responses()->create([
        'respondable_type' => $goingEvent->getMorphClass(),
        'respondable_id' => $goingEvent->id,
        'response_type' => 'going',
        'status' => 'active',
        'visibility' => 'public',
        'responded_at' => now(),
    ]);

    EventSubmission::factory()->for($submittedEvent)->for($user, 'submitter')->create();

    $response = $this->withSession(['locale' => 'ms'])
        ->actingAs($user)
        ->get('/dashboard');

    $response->assertOk()
        ->assertSee('Dashboard')
        ->assertDontSee('data-testid="dashboard-hero-shell"', false)
        ->assertDontSee('Majlis Saya')
        ->assertDontSee('Notifikasi Terkini')
        ->assertDontSee('Tindakan Pantas')
        ->assertDontSee('Sumbangan Saya')
        ->assertDontSee('Perancang Kehadiran')
        ->assertSee('Dashboard')
        ->assertSee('Urus Institusi')
        ->assertDontSee('Majlis Akan Hadir')
        ->assertDontSee('Yang perlu anda urus selepas ini')
        ->assertDontSee('Lihat lagi')
        ->assertDontSee('Approved');

    $response->assertDontSee('id="majlis-saya"', false);

    $html = $response->getContent();

    expect($html)->toBeString();

    $html = (string) $html;
    preg_match('/href="'.preg_quote(route('dashboard'), '/').'".*?>(.*?)<\/a>/s', $html, $dashboardMenuMatch);
    preg_match('/href="'.preg_quote(route('dashboard.institutions'), '/').'".*?>(.*?)<\/a>/s', $html, $institutionDashboardMenuMatch);

    $dashboardMenuText = trim(strip_tags($dashboardMenuMatch[1] ?? ''));
    $institutionDashboardMenuText = trim(strip_tags($institutionDashboardMenuMatch[1] ?? ''));

    expect($dashboardMenuText)->toBe('Dashboard')
        ->and($institutionDashboardMenuText)->toBe('Urus Institusi');
});

it('does not render saved or going majlis cards on the dashboard', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $institution = Institution::factory()->create();

    $event = Event::factory()->for($otherUser, 'owner')->for($institution)->create([
        'title' => 'Dashboard Majlis Card Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDay(),
    ]);

    app(ManageInteractionsAction::class)->bookmark($user, $event);

    $user->responses()->create([
        'respondable_type' => $event->getMorphClass(),
        'respondable_id' => $event->id,
        'response_type' => 'going',
        'status' => 'active',
        'visibility' => 'public',
        'responded_at' => now(),
    ]);

    $this->withSession(['locale' => 'en'])
        ->actingAs($user)
        ->get('/dashboard')
        ->assertOk()
        ->assertDontSee('id="majlis-saya"', false)
        ->assertDontSee('Dashboard Majlis Card Event');
});

it('renders the account settings notifications tab', function () {
    $user = User::factory()->create();

    $followedResponse = $this->withSession(['locale' => 'en'])
        ->actingAs($user)
        ->get(route('account-settings', ['tab' => 'notifications']));

    $followedResponse->assertOk()
        ->assertSee('Account Settings')
        ->assertSee('Choose what you want to hear about. We will handle how it reaches you.')
        ->assertSee('Open inbox')
        ->assertSee('Save changes')
        ->assertSee('wire:submit="saveNotificationPreferences"', false);
});

it('hides institution dashboard access for users without institution membership', function () {
    $user = User::factory()->create();

    $dashboardResponse = $this->withSession(['locale' => 'en'])
        ->actingAs($user)
        ->get('/dashboard');

    $dashboardResponse->assertOk()
        ->assertDontSee('Manage Institution');

    $this->actingAs($user)
        ->get(route('dashboard.institutions'))
        ->assertForbidden();
});

it('renders the institution dashboard picker as a plain selector without search UI', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Masjid Flux Pilihan']);

    $institution->members()->syncWithoutDetaching([$user->id => ['role' => 'admin']]);

    $response = $this->actingAs($user)
        ->get(route('dashboard.institutions', ['institution' => $institution->id]));

    $response->assertOk()
        ->assertSee('data-testid="institution-dashboard-picker"', false)
        ->assertSee('data-testid="institution-dashboard-select"', false)
        ->assertDontSee('data-testid="institution-dashboard-picker-option"', false)
        ->assertDontSee('Search institution...')
        ->assertSee('Masjid Flux Pilihan');
});

it('shows seven nearest majlis on the institution dashboard and links to the dedicated event list', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Masjid Senarai Majlis']);
    $otherInstitution = Institution::factory()->create(['name' => 'Masjid Luar']);

    $institution->members()->attach($user->id);

    foreach (range(1, 8) as $index) {
        Event::factory()->for($institution)->create([
            'title' => sprintf('Majlis Terdekat %02d', $index),
            'status' => 'approved',
            'visibility' => 'public',
            'starts_at' => now()->addDays($index),
        ]);
    }

    Event::factory()->for($otherInstitution)->create([
        'title' => 'Majlis Institusi Luar',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDay(),
    ]);

    $eventsUrl = route('dashboard.institutions.events', ['institution' => $institution->id]);

    $dashboardResponse = $this->withSession(['locale' => 'ms'])
        ->actingAs($user)
        ->get(route('dashboard.institutions', ['institution' => $institution->id]));

    $dashboardResponse->assertOk()
        ->assertSee('Majlis')
        ->assertSee('Lihat semua majlis')
        ->assertSee($eventsUrl, false)
        ->assertSeeInOrder([
            'Majlis Terdekat 01',
            'Majlis Terdekat 02',
            'Majlis Terdekat 03',
            'Majlis Terdekat 04',
            'Majlis Terdekat 05',
            'Majlis Terdekat 06',
            'Majlis Terdekat 07',
        ])
        ->assertDontSee('Majlis Terdekat 08')
        ->assertDontSee('Majlis Institusi Luar')
        ->assertDontSee('Program Saya')
        ->assertDontSee('Program Akan Datang')
        ->assertDontSee('Jumlah Program')
        ->assertDontSee('/js/filament/tables/tables.js', false);

    $eventsResponse = $this->withSession(['locale' => 'ms'])
        ->actingAs($user)
        ->get($eventsUrl);

    $eventsResponse->assertOk()
        ->assertSee('Senarai Majlis')
        ->assertSee('Majlis Terdekat 08')
        ->assertDontSee('Program Saya');
});

it('loads filament table assets after the core filament scripts on the institution event list page', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Masjid Table Assets']);

    $institution->members()->syncWithoutDetaching([$user->id => ['role' => 'admin']]);

    $response = $this->actingAs($user)
        ->get(route('dashboard.institutions.events', ['institution' => $institution->id]));

    $response->assertOk()
        ->assertSee('/js/filament/support/support.js', false)
        ->assertSee('/js/filament/tables/tables.js', false)
        ->assertSee('data-update-uri=', false);

    $html = $response->getContent();

    expect($html)->toBeString()
        ->and(strpos((string) $html, '/js/filament/support/support.js'))->toBeLessThan(strpos((string) $html, '/js/filament/tables/tables.js'));
});

it('merges overlapping planner relationships into one calendar entry', function () {
    $user = User::factory()->create();

    $event = Event::factory()->create([
        'title' => 'Merged Planner Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(2),
    ]);

    app(ManageInteractionsAction::class)->bookmark($user, $event);
    $user->responses()->create([
        'respondable_type' => $event->getMorphClass(),
        'respondable_id' => $event->id,
        'response_type' => 'going',
        'status' => 'active',
        'visibility' => 'public',
        'responded_at' => now(),
    ]);

    Registration::factory()->for($event)->forRegistrant($user)->create([
        'status' => 'confirmed',
    ]);

    $component = Livewire::actingAs($user)->test(UserDashboard::class);

    /** @var UserDashboard $instance */
    $instance = $component->instance();

    expect($instance->calendarEntries)->toHaveCount(1)
        ->and($instance->calendarEntries[0]['roles'])->toBe([
            'saved',
            'going',
        ])
        ->and($instance->upcomingAgenda)->toHaveCount(1)
        ->and($instance->summaryStats())->toBe(['going_count' => 1, 'saved_count' => 1]);

    $instance->savedEvents();
    $instance->goingEvents();

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        expect($instance->savedEvents())->toHaveCount(1)
            ->and($instance->goingEvents())->toHaveCount(1)
            ->and($instance->summaryStats())->toBe(['going_count' => 1, 'saved_count' => 1])
            ->and(DB::getQueryLog())->toBeEmpty();
    } finally {
        DB::disableQueryLog();
    }
});

it('shows institution profile and events for members without a separate registrations section', function () {
    $user = User::factory()->create();
    $attendee = User::factory()->create();

    $institution = Institution::factory()->create(['name' => 'Masjid Al-Ikhlas']);
    $otherInstitution = Institution::factory()->create(['name' => 'Masjid Al-Istiqamah']);

    $institution->members()->syncWithoutDetaching([$user->id => ['role' => 'admin']]);

    $eventInInstitution = Event::factory()->for($institution)->create([
        'title' => 'Institution Dashboard Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(5),
    ]);

    $person = Person::factory()->create([
        'name' => 'Ustaz Dashboard Person',
    ]);
    $reference = Reference::factory()->create([
        'title' => 'Kitab Dashboard Reference',
    ]);
    $space = Space::factory()->create([
        'name' => 'Dewan Utama Institusi',
    ]);

    $institution->spaces()->syncWithoutDetaching([$space->id]);
    $eventInInstitution->syncLocation(null, [(string) $space->id]);
    $eventInInstitution->persons()->attach($person->id);
    $eventInInstitution->references()->attach($reference->id);

    $eventOutsideInstitution = Event::factory()->for($otherInstitution)->create([
        'title' => 'Outside Institution Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(6),
    ]);

    Registration::factory()
        ->for($eventInInstitution)
        ->forRegistrant($attendee)
        ->withPrimaryParticipant('Ahmad Registrant', 'ahmad@example.com')
        ->create([
            'status' => 'confirmed',
        ]);

    Registration::factory()
        ->for($eventOutsideInstitution)
        ->withPrimaryParticipant('External Registrant')
        ->create([
            'status' => 'confirmed',
        ]);

    $response = $this->withSession(['locale' => 'en'])
        ->actingAs($user)
        ->get(route('dashboard.institutions', ['institution' => $institution->id]));

    $response->assertOk()
        ->assertSee('Masjid Al-Ikhlas')
        ->assertSee('Manage Institution')
        ->assertSee('Majlis')
        ->assertSee('View all majlis')
        ->assertSee('Waiting Review')
        ->assertSee('Summary Statistics')
        ->assertSee('Add Event')
        ->assertDontSee('Create Advanced Majlis')
        ->assertSee('Members & Roles')
        ->assertSee('Institution Dashboard Event')
        ->assertDontSee('Event List')
        ->assertDontSee('Ustaz Dashboard Person')
        ->assertDontSee('Kitab Dashboard Reference')
        ->assertDontSee('Add Child Event')
        ->assertDontSee('Event Registrations')
        ->assertDontSee('Registrations (All)')
        ->assertDontSee('Ahmad Registrant')
        ->assertDontSee('Outside Institution Event')
        ->assertDontSee('External Registrant');

    $response->assertDontSee('/js/filament/tables/tables.js', false);

    $eventsResponse = $this->withSession(['locale' => 'en'])
        ->actingAs($user)
        ->get(route('dashboard.institutions.events', ['institution' => $institution->id]));

    $eventsResponse->assertOk()
        ->assertSee('Masjid Al-Ikhlas')
        ->assertSee('Event List')
        ->assertSee('Speakers')
        ->assertSee('References')
        ->assertSee('Location')
        ->assertSee('Institution Dashboard Event')
        ->assertSee('Ustaz Dashboard Person')
        ->assertSee('Kitab Dashboard Reference')
        ->assertSee('Dewan Utama Institusi')
        ->assertDontSee('Event Registrations')
        ->assertDontSee('Registrations (All)')
        ->assertDontSee('Ahmad Registrant')
        ->assertDontSee('Outside Institution Event')
        ->assertDontSee('External Registrant');

    $response->assertSee(e(route('dashboard.institutions.events', ['institution' => $institution->id])), false);
    $response->assertSee(e(route('dashboard.institutions.submit-event', ['institution' => $institution->id])), false);
    $eventsResponse->assertSee(e(route('dashboard.institutions.submit-event', ['institution' => $institution->id, 'duplicate' => $eventInInstitution->id])), false);
});

it('only shows duplicate event links on the institution dashboard to users who can update the event', function () {
    $adminUser = User::factory()->create();
    $viewerUser = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Masjid Kebenaran Majlis']);

    $institution->members()->syncWithoutDetaching([
        $adminUser->id => ['role' => 'admin'],
        $viewerUser->id => ['role' => 'viewer'],
    ]);

    $event = Event::factory()->for($institution)->create([
        'title' => 'Permission Scoped Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(4),
    ]);

    $editEventUrl = e(EventResource::getUrl('edit', ['record' => $event], panel: 'ahli'));
    $duplicateEventUrl = e(route('dashboard.institutions.submit-event', ['institution' => $institution->id, 'duplicate' => $event->id]));

    $this->withSession(['locale' => 'en'])
        ->actingAs($adminUser)
        ->get(route('dashboard.institutions', ['institution' => $institution->id]))
        ->assertOk()
        ->assertSee($editEventUrl, false)
        ->assertSee($duplicateEventUrl, false);

    $this->withSession(['locale' => 'en'])
        ->actingAs($viewerUser)
        ->get(route('dashboard.institutions', ['institution' => $institution->id]))
        ->assertOk()
        ->assertDontSee($duplicateEventUrl, false);
});

it('hides scoped submit and duplicate links for inactive institution dashboards', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'name' => 'Masjid Tidak Aktif',
        'status' => 'inactive',
        'allow_public_event_submission' => true,
    ]);

    $institution->members()->syncWithoutDetaching([$user->id => ['role' => 'admin']]);

    $event = Event::factory()->for($institution)->create([
        'title' => 'Inactive Institution Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(4),
    ]);

    $editEventUrl = e(EventResource::getUrl('edit', ['record' => $event], panel: 'ahli'));
    $submitEventUrl = e(route('dashboard.institutions.submit-event', ['institution' => $institution->id]));
    $duplicateEventUrl = e(route('dashboard.institutions.submit-event', ['institution' => $institution->id, 'duplicate' => $event->id]));

    $this->withSession(['locale' => 'en'])
        ->actingAs($user)
        ->get(route('dashboard.institutions', ['institution' => $institution->id]))
        ->assertOk()
        ->assertSee('Inactive Institution Event')
        ->assertSee($editEventUrl, false)
        ->assertDontSee($submitEventUrl, false)
        ->assertDontSee($duplicateEventUrl, false);

    $this->withSession(['locale' => 'en'])
        ->actingAs($user)
        ->get(route('dashboard.institutions.submit-event', ['institution' => $institution->id, 'duplicate' => $event->id]))
        ->assertForbidden();
});

it('renders institution event list dates with translated times or prayer labels', function () {
    $user = User::factory()->create([
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);
    $institution = Institution::factory()->create(['name' => 'Masjid Format Masa']);

    $institution->members()->syncWithoutDetaching([$user->id => ['role' => 'admin']]);

    $absoluteStartsAt = Carbon::create(2026, 4, 15, 11, 25, 0, 'UTC');
    $prayerStartsAt = Carbon::create(2026, 4, 16, 11, 55, 0, 'UTC');

    Event::factory()->for($institution)->create([
        'title' => 'Majlis Masa Biasa',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => $absoluteStartsAt,
        'timing_mode' => 'absolute',
        'prayer_reference' => null,
        'prayer_offset' => null,
        'prayer_display_text' => null,
    ]);

    Event::factory()->for($institution)->kuliahMaghrib()->create([
        'title' => 'Majlis Selepas Maghrib',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => $prayerStartsAt,
    ]);

    $expectedAbsoluteLabel = $absoluteStartsAt->copy()
        ->timezone('Asia/Kuala_Lumpur')
        ->locale('ms')
        ->translatedFormat('d M Y, h:i A');

    $expectedPrayerLabel = $prayerStartsAt->copy()
        ->timezone('Asia/Kuala_Lumpur')
        ->locale('ms')
        ->translatedFormat('d M Y').', Selepas Maghrib';

    $this->withSession(['locale' => 'ms'])
        ->actingAs($user)
        ->get(route('dashboard.institutions.events', ['institution' => $institution->id]))
        ->assertOk()
        ->assertSee($expectedAbsoluteLabel)
        ->assertSee($expectedPrayerLabel);
});

it('highlights institution events that are waiting approval', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Masjid Menunggu Kelulusan']);

    $institution->members()->attach($user->id);

    Event::factory()->for($institution)->create([
        'title' => 'Pending Institution Dashboard Event',
        'status' => 'pending',
        'visibility' => 'public',
        'starts_at' => now()->addDays(3),
    ]);

    $response = $this->withSession(['locale' => 'en'])
        ->actingAs($user)
        ->get(route('dashboard.institutions', ['institution' => $institution->id]));

    $response->assertOk()
        ->assertSee('Pending Institution Dashboard Event')
        ->assertSee('Pending');
});

it('filters and sorts institution events on the dedicated event list page', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Masjid Tapis Majlis']);
    $otherInstitution = Institution::factory()->create();

    $institution->members()->attach($user->id);

    $zuluEvent = Event::factory()->for($institution)->create([
        'title' => 'Zulu Public Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(3),
    ]);

    $alphaEvent = Event::factory()->for($institution)->create([
        'title' => 'Alpha Hidden Pending Event',
        'status' => 'pending',
        'visibility' => 'private',
        'starts_at' => now()->addDays(1),
    ]);

    $betaEvent = Event::factory()->for($institution)->create([
        'title' => 'Beta Unlisted Event',
        'status' => 'approved',
        'visibility' => 'unlisted',
        'starts_at' => now()->addDays(2),
    ]);

    $outsideEvent = Event::factory()->for($otherInstitution)->create([
        'title' => 'Outside Event',
        'status' => 'pending',
        'visibility' => 'private',
        'starts_at' => now()->addDays(4),
    ]);

    Registration::factory()->for($zuluEvent)->create();
    Registration::factory()->for($zuluEvent)->create();
    Registration::factory()->for($betaEvent)->create();

    $filteredResponse = $this->withSession(['locale' => 'en'])
        ->actingAs($user)
        ->get(route('dashboard.institutions.events', [
            'institution' => $institution->id,
            'event_search' => 'alpha',
            'event_status' => 'pending',
            'event_visibility' => 'private',
        ]));

    $filteredResponse->assertOk()
        ->assertSee('Alpha Hidden Pending Event')
        ->assertDontSee('Zulu Public Event')
        ->assertDontSee('Beta Unlisted Event')
        ->assertDontSee('Outside Event');

    $sortedResponse = $this->withSession(['locale' => 'en'])
        ->actingAs($user)
        ->get(route('dashboard.institutions.events', [
            'institution' => $institution->id,
            'event_sort' => 'title_asc',
        ]));

    $sortedResponse->assertOk()
        ->assertSeeInOrder([
            'Alpha Hidden Pending Event',
            'Beta Unlisted Event',
            'Zulu Public Event',
        ]);

    $tableTest = Livewire::withQueryParams(['institution' => $institution->id])
        ->actingAs($user)
        ->test(InstitutionDashboard::class)
        ->set('eventListPage', true)
        ->assertTableColumnExists('title')
        ->assertTableColumnExists('starts_at')
        ->assertTableColumnExists('status')
        ->assertTableColumnExists('person_names')
        ->assertTableColumnExists('reference_titles')
        ->assertTableColumnExists('primaryLocation.venueSpace.name')
        ->assertTableColumnExists('dashboard_registrations_count')
        ->assertTableColumnExists('visibility')
        ->assertTableColumnExists('status')
        ->searchTable('alpha')
        ->filterTable('status', 'pending')
        ->filterTable('visibility', EventVisibility::Private->value)
        ->assertCanSeeTableRecords([$alphaEvent])
        ->assertCanNotSeeTableRecords([$zuluEvent, $betaEvent, $outsideEvent]);

    /** @var InstitutionDashboard $tableInstance */
    $tableInstance = $tableTest->instance();

    // Status stays visible by default (primary dashboard signal); secondary columns start hidden.
    expect($tableInstance->getTable()->getColumn('dashboard_registrations_count')?->isToggledHiddenByDefault())->toBeTrue()
        ->and($tableInstance->getTable()->getColumn('visibility')?->isToggledHiddenByDefault())->toBeTrue()
        ->and($tableInstance->getTable()->getColumn('status')?->isToggledHiddenByDefault())->toBeFalse();

    Livewire::withQueryParams(['institution' => $institution->id])
        ->actingAs($user)
        ->test(InstitutionDashboard::class)
        ->set('eventListPage', true)
        ->sortTable('title', 'asc')
        ->assertCanSeeTableRecords([$alphaEvent, $betaEvent, $zuluEvent], true)
        ->assertCanNotSeeTableRecords([$outsideEvent]);

    Livewire::withQueryParams(['institution' => $institution->id])
        ->actingAs($user)
        ->test(InstitutionDashboard::class)
        ->set('eventListPage', true)
        ->set('eventSort', 'pending_first')
        ->assertCanSeeTableRecords([$alphaEvent, $betaEvent, $zuluEvent], true)
        ->assertCanNotSeeTableRecords([$outsideEvent]);

    Livewire::withQueryParams(['institution' => $institution->id])
        ->actingAs($user)
        ->test(InstitutionDashboard::class)
        ->set('eventListPage', true)
        ->set('eventSort', 'registrations_desc')
        ->assertCanSeeTableRecords([$zuluEvent, $betaEvent, $alphaEvent], true)
        ->assertCanNotSeeTableRecords([$outsideEvent]);
});

it('switches the institution event table scope without retaining prior records', function () {
    $user = User::factory()->create();
    $first = Institution::factory()->create();
    $second = Institution::factory()->create();

    $first->members()->attach($user->id);
    $second->members()->attach($user->id);

    $firstEvent = Event::factory()->for($first)->create([
        'title' => 'First Institution Only',
        'status' => 'approved',
        'visibility' => 'public',
    ]);
    $secondEvent = Event::factory()->for($second)->create([
        'title' => 'Second Institution Only',
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    Livewire::withQueryParams(['institution' => (string) $first->getKey()])
        ->actingAs($user)
        ->test(InstitutionDashboard::class)
        ->set('eventListPage', true)
        ->assertCanSeeTableRecords([$firstEvent])
        ->assertCanNotSeeTableRecords([$secondEvent])
        ->set('institutionId', (string) $second->getKey())
        ->assertCanSeeTableRecords([$secondEvent])
        ->assertCanNotSeeTableRecords([$firstEvent])
        ->set('institutionId', (string) $first->getKey())
        ->assertCanSeeTableRecords([$firstEvent])
        ->assertCanNotSeeTableRecords([$secondEvent]);
});

it('paginates institution events on the dedicated event list page', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Masjid Paginate']);

    $institution->members()->attach($user->id);

    $events = collect();

    foreach (range(1, 9) as $index) {
        $events->push(Event::factory()->for($institution)->create([
            'title' => sprintf('Paged Institution Event %02d', $index),
            'status' => 'approved',
            'visibility' => 'public',
            'starts_at' => now()->addDays($index),
        ]));
    }

    $pageOne = $this->actingAs($user)
        ->get(route('dashboard.institutions.events', [
            'institution' => $institution->id,
            'event_sort' => 'title_asc',
            'event_per_page' => 8,
        ]));

    $pageOne->assertOk()
        ->assertSee('Paged Institution Event 01')
        ->assertSee('Paged Institution Event 08')
        ->assertDontSee('Paged Institution Event 09');

    $paginationTest = Livewire::withQueryParams([
        'institution' => $institution->id,
        'event_sort' => 'title_asc',
        'event_per_page' => 8,
    ])
        ->actingAs($user)
        ->test(InstitutionDashboard::class);

    /** @var InstitutionDashboard $paginationInstance */
    $paginationInstance = $paginationTest->instance();

    expect($paginationInstance->getTable()->getPaginationMode())->toBe(PaginationMode::Default)
        ->and($paginationInstance->getTable()->hasExtremePaginationLinks())->toBeTrue();

    $pageTwo = $this->actingAs($user)
        ->get(route('dashboard.institutions.events', [
            'institution' => $institution->id,
            'event_sort' => 'title_asc',
            'event_per_page' => 8,
            'institution_events_page' => 2,
        ]));

    $pageTwo->assertOk()
        ->assertSee('Paged Institution Event 09')
        ->assertDontSee('Paged Institution Event 01');
});

it('clearly distinguishes public and internal institution data for members', function () {
    $user = User::factory()->create();
    $attendee = User::factory()->create();

    $institution = Institution::factory()->create(['name' => 'Masjid Pemisahan Scope']);
    $institution->members()->attach($user->id);

    $publicEvent = Event::factory()->for($institution)->create([
        'title' => 'Public Institution Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(2),
    ]);

    $internalEvent = Event::factory()->for($institution)->create([
        'title' => 'Internal Institution Event',
        'visibility' => 'private',
        'status' => 'approved',
        'starts_at' => now()->addDays(4),
    ]);

    Registration::factory()
        ->for($publicEvent)
        ->forRegistrant($attendee)
        ->withPrimaryParticipant('Public Event Registrant')
        ->create([
            'status' => 'confirmed',
        ]);

    Registration::factory()
        ->for($internalEvent)
        ->forRegistrant($attendee)
        ->withPrimaryParticipant('Internal Event Registrant')
        ->create([
            'status' => 'confirmed',
        ]);

    $response = $this->withSession(['locale' => 'en'])
        ->actingAs($user)
        ->get(route('dashboard.institutions', ['institution' => $institution->id]));

    $response->assertOk()
        ->assertSee('Masjid Pemisahan Scope')
        ->assertSee('Public Institution Event')
        ->assertSee('Internal Institution Event')
        ->assertDontSee('Public Event Registrant')
        ->assertDontSee('Internal Event Registrant');
});

it('lets institution owners and admins add members and manage scoped roles from the dashboard', function () {
    $adminUser = User::factory()->create();
    $memberUser = User::factory()->create([
        'email' => 'new-member@example.test',
    ]);
    $institution = Institution::factory()->create(['name' => 'Masjid Ahli Dashboard']);

    $institution->members()->syncWithoutDetaching([$adminUser->id => ['role' => 'admin']]);

    Livewire::withQueryParams(['institution' => $institution->id])
        ->actingAs($adminUser)
        ->test(InstitutionDashboard::class)
        ->set('newMemberEmail', $memberUser->email)
        ->set('newMemberRoleId', 'viewer')
        ->call('addMember')
        ->assertHasNoErrors()
        ->assertSet('newMemberEmail', '')
        ->assertSet('newMemberRoleId', '');

    $response = $this->withSession(['locale' => 'en'])
        ->actingAs($adminUser)
        ->get(route('dashboard.institutions', ['institution' => $institution->id]));

    $response->assertOk()
        ->assertSee('Members & Roles')
        ->assertSee('Manage Invitations');

    expect($institution->fresh()->members()->whereKey($memberUser->id)->exists())->toBeTrue();

    $memberRoleNames = app(MemberRoleCatalog::class)->roleNamesFor($memberUser->fresh(), MemberSubjectType::Institution);

    expect($memberRoleNames)->toBe(['viewer']);

    Livewire::withQueryParams(['institution' => $institution->id])
        ->actingAs($adminUser)
        ->test(InstitutionDashboard::class)
        ->call('startEditingMemberRoles', $memberUser->id)
        ->set('editingMemberRoleId', 'editor')
        ->call('saveMemberRoles')
        ->assertHasNoErrors()
        ->assertSet('editingMemberId', null)
        ->assertSet('editingMemberRoleId', '');

    $updatedRoleNames = app(MemberRoleCatalog::class)->roleNamesFor($memberUser->fresh(), MemberSubjectType::Institution);

    expect($updatedRoleNames)->toBe(['editor']);

    Livewire::withQueryParams(['institution' => $institution->id])
        ->actingAs($adminUser)
        ->test(InstitutionDashboard::class)
        ->call('removeMember', $memberUser->id)
        ->assertHasNoErrors();

    expect($institution->fresh()->members()->whereKey($memberUser->id)->exists())->toBeFalse()
        ->and(app(MemberRoleCatalog::class)->roleNamesFor($memberUser->fresh(), MemberSubjectType::Institution))->toBeEmpty();
});

it('only lets institution owners and admins manage members and never removes owners', function () {
    $ownerUser = User::factory()->create();
    $adminUser = User::factory()->create();
    $viewerUser = User::factory()->create();
    $newMember = User::factory()->create([
        'email' => 'candidate-member@example.test',
    ]);
    $institution = Institution::factory()->create(['name' => 'Masjid Role Rules']);

    $institution->members()->syncWithoutDetaching([
        $ownerUser->id => ['role' => 'owner'],
        $adminUser->id => ['role' => 'admin'],
        $viewerUser->id => ['role' => 'viewer'],
    ]);

    $response = $this->withSession(['locale' => 'en'])
        ->actingAs($viewerUser)
        ->get(route('dashboard.institutions', ['institution' => $institution->id]));

    $response->assertOk()
        ->assertDontSee('Members & Roles')
        ->assertDontSee('Add Member')
        ->assertDontSee('Remove')
        ->assertDontSee('Owner cannot be removed');

    Livewire::withQueryParams(['institution' => $institution->id])
        ->actingAs($viewerUser)
        ->test(InstitutionDashboard::class)
        ->set('newMemberEmail', $newMember->email)
        ->set('newMemberRoleId', 'viewer')
        ->call('addMember');

    expect($institution->fresh()->members()->whereKey($newMember->id)->exists())->toBeFalse();

    Livewire::withQueryParams(['institution' => $institution->id])
        ->actingAs($adminUser)
        ->test(InstitutionDashboard::class)
        ->call('startEditingMemberRoles', $ownerUser->id)
        ->assertDispatched('app-toast')
        ->assertSet('editingMemberId', null);

    Livewire::withQueryParams(['institution' => $institution->id])
        ->actingAs($adminUser)
        ->test(InstitutionDashboard::class)
        ->call('removeMember', $ownerUser->id)
        ->assertDispatched('app-toast');

    expect($institution->fresh()->members()->whereKey($ownerUser->id)->exists())->toBeTrue()
        ->and($institution->fresh()->members()->whereKey($ownerUser->id)->firstOrFail()->pivot->role)->toBe('owner');
});

it('links institution admins to the suggest update page', function () {
    $adminUser = User::factory()->create();
    $institution = Institution::factory()->create([
        'name' => 'Masjid Dashboard Edit',
        'status' => 'verified',
    ]);

    $institution->members()->syncWithoutDetaching([$adminUser->id => ['role' => 'admin']]);

    $institutionEditUrl = route('contributions.suggest-update', [
        'subjectType' => ContributionSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->slug,
    ]);

    $this->withSession(['locale' => 'en'])
        ->actingAs($adminUser)
        ->get(route('dashboard.institutions', ['institution' => $institution->id]))
        ->assertOk()
        ->assertSee('Edit Institution')
        ->assertSee($institutionEditUrl, false);
});

it('does not show the institution edit link to institution viewers', function () {
    $viewerUser = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);

    $institution->members()->syncWithoutDetaching([$viewerUser->id => ['role' => 'viewer']]);

    $this->actingAs($viewerUser)
        ->get(route('dashboard.institutions', ['institution' => $institution->id]))
        ->assertOk()
        ->assertDontSee('Edit Institution');
});

it('forbids selecting institutions the user does not belong to', function () {
    $user = User::factory()->create();

    $memberInstitution = Institution::factory()->create();
    $nonMemberInstitution = Institution::factory()->create();

    $memberInstitution->members()->attach($user->id);

    $this->actingAs($user)
        ->get(route('dashboard.institutions', ['institution' => $nonMemberInstitution->id]))
        ->assertForbidden();
});

it('paginates merged planner roles in chronological order without repeating events', function (): void {
    $events = collect(range(1, 8))->map(static fn (int $index): Event => Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays($index),
    ]));
    $ids = $events->pluck('id')->all();
    $reader = app(EventScheduleReads::class);
    $first = $reader->plannerMajlisPage(array_slice($ids, 0, 5), array_slice($ids, 3), 1, 6);
    $second = $reader->plannerMajlisPage(array_slice($ids, 0, 5), array_slice($ids, 3), 2, 6);

    expect($first['total'])->toBe(8)
        ->and($second['total'])->toBe(8)
        ->and(array_map(static fn (array $item): string => $item['event']->id, $first['items']))->toBe(array_slice($ids, 0, 6))
        ->and(array_map(static fn (array $item): string => $item['event']->id, $second['items']))->toBe(array_slice($ids, 6))
        ->and($first['items'][3]['roles'])->toBe(['saved', 'going'])
        ->and($first['items'][4]['roles'])->toBe(['saved', 'going'])
        ->and($second['items'][0]['roles'])->toBe(['going']);
});


it('paginates planner agenda and saved buckets without rehydrating unrelated rows', function (): void {
    $user = User::factory()->create();
    $events = collect(range(1, 9))->map(function (int $index) use ($user): Event {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDays($index),
        ]);
        app(ManageInteractionsAction::class)->bookmark($user, $event);

        return $event;
    });

    $instance = Livewire::actingAs($user)->test(UserDashboard::class)->instance();
    expect($instance->paginatedSavedEvents()->total())->toBe(9)
        ->and($instance->paginatedSavedEvents()->count())->toBe(3)
        ->and($instance->nextAgendaItem()['id'])->toBe($events->first()->id)
        ->and($instance->paginatedAgenda()->total())->toBe(8)
        ->and($instance->paginatedAgenda()->count())->toBe(6)
        ->and($instance->paginatedAgenda()->items()[0]['id'])->toBe($events[1]->id);
});
