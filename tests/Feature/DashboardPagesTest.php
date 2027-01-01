<?php

use AIArmada\Communications\Enums\NotificationFamily;
use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use App\Features\Events\Api\EventScheduleReads;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Identity\EntryPoints\Livewire\Pages\Dashboard\UserDashboard;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Features\Registration\Models\EventCheckin;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use Database\Factories\SavedSearchFactory;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('requires authentication for the user dashboard and removes legacy management routes', function () {
    expect(route('dashboard'))->toEndWith('/dashboard')
        ->and(route('account-settings'))->toEndWith('/tetapan')
        ->and(Route::has('dashboard.institutions'))->toBeFalse()
        ->and(Route::has('dashboard.institutions.events'))->toBeFalse()
        ->and(Route::has('dashboard.institutions.submit-event'))->toBeFalse()
        ->and(Route::has('dashboard.events.create-advanced'))->toBeFalse();

    $this->get('/dashboard')->assertRedirect(route('login'));
    $this->get('/notifications')->assertRedirect(route('login'));
    $this->get('/tetapan')->assertRedirect(route('login'));
    $this->get('/dashboard/institusi')->assertNotFound();
    $this->get('/dashboard/institusi/senarai-majlis')->assertNotFound();
    $this->get('/dashboard/institusi/tambah-majlis')->assertNotFound();
    $this->get('/dashboard/majlis/cipta-lanjutan')->assertNotFound();
});

it('renders the reference-inspired user dashboard with a real saved search panel', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $institution = Institution::factory()->create(['name' => 'Masjid Al-Hidayah']);
    $otherInstitution = Institution::factory()->create(['name' => 'Masjid Al-Furqan']);

    addTestMember($institution, $user, 'viewer');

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

    SavedSearchFactory::new()->for($user)->create([
        'name' => 'Kuliah KL Daily',
    ]);

    SavedSearchFactory::new()->for($otherUser)->create([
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

    SavedSearchFactory::new()->for($user)->create([
        'name' => 'Kuliah Subuh KL',
    ]);

    $response = $this->withSession(['locale' => 'en'])
        ->actingAs($user)
        ->get('/dashboard');

    $response->assertOk()
        ->assertDontSee('Planner menu')
        ->assertDontSee('planner-calendar', false)
        ->assertDontSee('id="ikuti"', false)
        ->assertDontSee('data-testid="dashboard-follow-institution-covers"', false)
        ->assertDontSee('data-testid="dashboard-follow-reference-stack"', false)
        ->assertDontSee('data-testid="dashboard-follow-search-preview"', false)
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

it('renders a valid event management link on the user dashboard for manageable events', function () {
    $user = User::factory()->create();

    $event = Event::factory()->for($user, 'owner')->create([
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(3),
    ]);

    $expectedManagementUrl = app(App\Platform\Admin\UrusUrl::class)->routeFor(
        App\Features\Membership\Api\MemberSubjectType::Event,
        (string) $event->getKey(),
        'events/'.$event->getKey(),
    );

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

    addTestMember($institution, $user, 'viewer');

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
    $institutionTenant = urusTenantForSubject($institution);
    preg_match('/href="'.\preg_quote(App\Features\Institutions\EntryPoints\Filament\Urus\Resources\Institutions\InstitutionResource::getUrl('index', panel: 'urus', tenant: $institutionTenant), '/').'".*?>(.*?)<\/a>/s', $html, $institutionDashboardMenuMatch);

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
