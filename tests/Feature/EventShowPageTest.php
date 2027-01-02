<?php

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Contacting\Enums\ContactMethodType;
use AIArmada\Engagement\Features\Counters\Actions\UpdateEngagementCountersAction;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Data\ScheduleKind;
use AIArmada\Events\Features\Catalog\Models\EventInvolvement;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventRole;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\References\Enums\ReferenceType;
use AIArmada\Seating\Contracts\SeatingMode;
use App\Features\Events\Actions\Scheduling\SyncEventScheduleAction;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Api\PublicScheduleSlug;
use App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource;
use App\Features\Events\EntryPoints\Livewire\Pages\Show;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\References\Models\Reference;
use App\Models\User;
use App\Platform\Admin\UrusUrl;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

describe('Event Show Page Going Feature', function () {
    afterEach(function () {
        Carbon::setTestNow();
    });

    it('renders the canonical event url in the head metadata', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
        ]);

        $canonicalUrl = route('events.show', $event);

        $this->get($canonicalUrl)
            ->assertOk()
            ->assertSee('<link rel="canonical" href="'.$canonicalUrl.'">', false);
    });

    it('renders indexable robots metadata for approved public events', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
        ]);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('<meta name="robots" content="index, follow">', false);
    });

    it('renders noindex robots metadata for pending public events', function () {
        $event = Event::factory()->create([
            'status' => 'pending',
            'visibility' => 'public',
            'published_at' => null,
            'starts_at' => now()->addDay(),
        ]);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false);
    });

    it('renders noindex robots metadata for unlisted events', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'unlisted',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
        ]);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false);
    });

    it('renders only publicly visible references on a public event page', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDay(),
        ]);
        $publishedPendingReference = Reference::factory()->pending()->create([
            'title' => 'Published Pending Event Reference',
        ]);
        $unpublishedReference = Reference::factory()->pending()->unpublished()->create([
            'title' => 'Unpublished Event Reference',
        ]);

        $event->references()->attach([
            $publishedPendingReference->getKey(),
            $unpublishedReference->getKey(),
        ]);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('Published Pending Event Reference')
            ->assertDontSee('Unpublished Event Reference');
    });

    it('renders Open Graph preview image metadata for events', function () {
        $event = Event::factory()->create([
            'title' => 'Kuliah Hadis Mingguan',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
        ]);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('<meta property="og:image" content="https://ilmu360.test/kongsi/kad/'.$event->slug, false)
            ->assertSee('<meta property="og:image:alt" content="Kuliah Hadis Mingguan', false)
            ->assertSee('<meta name="twitter:image" content="https://ilmu360.test/kongsi/kad/'.$event->slug, false);
    });

    it('shows the going button for future events', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
        ]);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee(__('Akan Hadir'));
    });

    it('does not show a duplicate event link on public event pages', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
        ]);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertDontSee(__('Duplikasi Majlis'))
            ->assertDontSee(route('submit-event.create', ['duplicate' => $event]), false);
    });

    it('does not show the going button for past events', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subWeek(),
            'starts_at' => now()->subDay(),
            'ends_at' => now()->subDay()->addHour(),
        ]);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertDontSee(__('Akan Hadir'));
    });

    it('treats events without ends_at as past once the fallback window has elapsed', function () {
        Carbon::setTestNow(Carbon::parse('2026-04-02 21:30:00', 'Asia/Kuala_Lumpur'));

        $event = Event::factory()->create([
            'timezone' => 'Asia/Kuala_Lumpur',
            'status' => 'draft',
            'published_at' => null,
        ]);
        app(SyncEventScheduleAction::class)->execute(
            $event,
            ScheduleKind::Single,
            Carbon::parse('2026-04-02 18:30:00', 'Asia/Kuala_Lumpur')->utc(),
            null,
            'Asia/Kuala_Lumpur',
            TimingMode::Absolute,
        );
        $event->refresh();

        $component = new Show;
        $component->event = $event;

        expect($component->eventTimeStatus())->toBe('past');
    });

    it('treats events without ends_at as happening now within the fallback window', function () {
        Carbon::setTestNow(Carbon::parse('2026-04-02 20:30:00', 'Asia/Kuala_Lumpur'));

        $event = Event::factory()->create([
            'timezone' => 'Asia/Kuala_Lumpur',
            'status' => 'draft',
            'published_at' => null,
        ]);
        app(SyncEventScheduleAction::class)->execute(
            $event,
            ScheduleKind::Single,
            Carbon::parse('2026-04-02 19:45:00', 'Asia/Kuala_Lumpur')->utc(),
            null,
            'Asia/Kuala_Lumpur',
            TimingMode::Absolute,
        );
        $event->refresh();

        $component = new Show;
        $component->event = $event;

        expect($component->eventTimeStatus())->toBe('happening_now');
    });

    it('authenticated user can toggle going status via livewire', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
        ]);

        $this->actingAs($user);

        OwnerContext::withOwner(null, fn () => Livewire::test('pages.events.show', ['event' => $event->fresh()]))
            ->assertSet('isGoing', false)
            ->call('toggleGoing')
            ->assertSet('isGoing', true);

        expect(app(UpdateEngagementCountersAction::class)->countResponses($event, 'going'))->toBe(1)
            ->and($event->goingBy()->forResponder($user)->active()->exists())->toBeTrue();
    });

    it('keeps going available for an ongoing event', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHour(),
        ]);

        $this->actingAs($user);

        OwnerContext::withOwner(null, fn () => Livewire::test('pages.events.show', ['event' => $event->fresh()]))
            ->call('toggleGoing')
            ->assertSet('isGoing', true);

        expect($event->goingBy()->forResponder($user)->active()->exists())->toBeTrue();
    });

    it('blocks marking going after the event has ended', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->subHours(2),
            'ends_at' => now()->subHour(),
        ]);

        $this->actingAs($user);

        OwnerContext::withOwner(null, fn () => Livewire::test('pages.events.show', ['event' => $event->fresh()]))
            ->call('toggleGoing')
            ->assertSet('isGoing', false);

        expect($event->goingBy()->forResponder($user)->active()->exists())->toBeFalse();
    });

    it('authenticated user can toggle off going status via livewire', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
        ]);

        $user->respond($event, 'going');

        $this->actingAs($user);

        OwnerContext::withOwner(null, fn () => Livewire::test('pages.events.show', ['event' => $event->fresh()]))
            ->assertSet('isGoing', true)
            ->call('toggleGoing')
            ->assertSet('isGoing', false);

        expect(app(UpdateEngagementCountersAction::class)->countResponses($event, 'going'))->toBe(0)
            ->and($event->goingBy()->forResponder($user)->active()->exists())->toBeFalse();
    });

    it('redirects guests to login when trying to toggle going', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
        ]);

        OwnerContext::withOwner(null, fn () => Livewire::test('pages.events.show', ['event' => $event->fresh()]))
            ->call('toggleGoing')
            ->assertRedirect(route('login', ['redirect' => route('events.show', $event, absolute: false)]));
    });

    it('preserves the event url in guest auth links', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
        ]);

        $eventUrl = route('events.show', $event, absolute: false);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('href="'.route('register', ['redirect' => $eventUrl]).'"', false)
            ->assertSee('href="'.route('login', ['redirect' => $eventUrl]).'"', false);
    });

    it('does not leak alpine share state into the rendered body text', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
        ]);

        $response = $this->get(route('events.show', $event));

        $response->assertOk();

        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML($response->getContent());
        libxml_clear_errors();

        $body = $dom->getElementsByTagName('body')->item(0);
        $bodyText = $body?->textContent ?? '';

        expect($bodyText)->not->toContain('shareModalOpen: false')->not->toContain("copyLink(shouldTrack = true, provider = 'copy_link')");
    });

    it('shows correct going count in the UI', function () {
        $users = User::factory()->count(5)->create();
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
        ]);

        foreach ($users as $user) {
            $user->respond($event, 'going');
        }

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee(__('Akan Hadir'));

        expect(withGlobalOwnerContext(fn (): int => app(UpdateEngagementCountersAction::class)->countResponses($event, 'going')))->toBe(5);
    });
});

it('shows the event edit action to admins', function (): void {
    config(['permission.teams' => false]);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $roleClass = app(PermissionRegistrar::class)->getRoleClass();
    if (! $roleClass::where('name', 'admin')->exists()) {
        $roleClass::create(['name' => 'admin', 'guard_name' => 'web']);
    }

    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
    ]);
    $editUrl = e(EventResource::getUrl('edit', [
        'record' => $event->id,
    ], panel: 'admin'));

    $this->actingAs($admin)
        ->get(route('events.show', $event))
        ->assertSuccessful()
        ->assertSee('data-testid="event-admin-edit-button"', false)
        ->assertSee($editUrl, false)
        ->assertSee(__('Edit'));
});

it('does not show the event edit action to non-admin viewers', function (): void {
    $viewer = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
    ]);

    $this->actingAs($viewer)
        ->get(route('events.show', $event))
        ->assertSuccessful()
        ->assertDontSee('data-testid="event-admin-edit-button"', false);
});

it('resolves the public event edit link to a workspace where the viewer can edit', function (): void {
    $viewer = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);
    addTestMember($institution, $viewer, MemberRole::Viewer);

    $event = Event::factory()->create([
        'title' => 'Mixed Workspace Edit Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'institution_id' => (string) $institution->getKey(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);
    addTestMember($event, $viewer, MemberRole::Owner);

    $eventTenant = urusTenantForSubject($event);
    $institutionTenant = urusTenantForSubject($institution);
    $expectedUrl = app(UrusUrl::class)->resourceUrl(
        $eventTenant,
        EventResource::class,
        'edit',
        ['record' => $event->getKey()],
    );
    $wrongUrl = app(UrusUrl::class)->resourceUrl(
        $institutionTenant,
        EventResource::class,
        'edit',
        ['record' => $event->getKey()],
    );

    expect($expectedUrl)->toBeString()
        ->and($wrongUrl)->toBeString();

    $this->actingAs($viewer)
        ->get(route('events.show', $event))
        ->assertSuccessful()
        ->assertSee('data-testid="event-admin-edit-button"', false)
        ->assertSee(e($expectedUrl), false)
        ->assertDontSee(e($wrongUrl), false);
});

it('resolves public edit links to the direct event workspace for speaker admins who also own the event', function (): void {
    $viewer = User::factory()->create();
    $person = Person::factory()->create(['name' => 'Speaker Admin Owner', 'status' => 'verified']);
    addTestMember($person, $viewer, MemberRole::Admin);

    $event = Event::factory()->create([
        'title' => 'Speaker Admin Direct Event Owner',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);
    OwnerContext::withOwner(null, fn () => $event->persons()->attach((string) $person->getKey(), ['sort_order' => 1]));
    addTestMember($event, $viewer, MemberRole::Owner);

    $eventTenant = urusTenantForSubject($event);
    $personTenant = urusTenantForSubject($person);
    $expectedUrl = app(UrusUrl::class)->resourceUrl(
        $eventTenant,
        EventResource::class,
        'edit',
        ['record' => $event->getKey()],
    );
    $wrongUrl = app(UrusUrl::class)->resourceUrl(
        $personTenant,
        EventResource::class,
        'edit',
        ['record' => $event->getKey()],
    );

    expect($expectedUrl)->toBeString()
        ->and($wrongUrl)->toBeString();

    $this->actingAs($viewer)
        ->get(route('events.show', $event))
        ->assertSuccessful()
        ->assertSee(e($expectedUrl), false)
        ->assertDontSee(e($wrongUrl), false);

    $this->actingAs($viewer)
        ->get($expectedUrl)
        ->assertSuccessful();
});

it('renders occurrence sessions with session timing expressions and roles', function (): void {
    $event = Event::factory()->create([
        'title' => 'Program Berlapis Ujian',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay()->setTime(20, 0),
        'ends_at' => now()->addDay()->setTime(23, 0),
    ]);
    $occurrence = $event->primaryOccurrence;
    $person = Person::factory()->create(['name' => 'Ustaz Sesi Ujian', 'status' => 'verified']);

    expect($occurrence)->not->toBeNull();

    if ($occurrence === null) {
        return;
    }

    $session = EventSession::query()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'title' => 'Sesi Selepas Maghrib',
        'slug' => 'sesi-selepas-maghrib',
        'summary' => 'Sesi yang dipaparkan di bawah occurrence.',
        'starts_at' => now()->addDay()->setTime(20, 15),
        'ends_at' => now()->addDay()->setTime(21, 45),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => 'published',
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
        'sort_order' => 1,
    ]);
    $role = EventRole::factory()->create([
        'code' => EventKeyPersonRole::Speaker->value,
        'name' => EventKeyPersonRole::Speaker->getLabel(),
    ]);

    EventInvolvement::query()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_session_id' => $session->id,
        'involveable_type' => 'person',
        'involveable_id' => $person->id,
        'event_role_id' => $role->id,
        'role_code' => EventKeyPersonRole::Speaker->value,
        'status' => 'active',
        'visibility' => 'public',
        'sort_order' => 1,
    ]);

    EventTimeExpression::query()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_session_id' => $session->id,
        'time_mode' => 'prayer_relative',
        'anchor_type' => 'prayer',
        'anchor_code' => 'maghrib',
        'relation' => 'after',
        'offset_minutes' => 5,
        'display_label' => 'Selepas Maghrib',
    ]);

    $this->get(route('events.show', $event))
        ->assertOk()
        ->assertSee('data-testid="event-schedule-section"', false)
        ->assertSee('Program Berlapis Ujian')
        ->assertSee('Sesi Selepas Maghrib')
        ->assertSee('Selepas Maghrib')
        ->assertSee('Ustaz Sesi Ujian')
        ->assertSee(__('Event Schedule'));
});

it('renders every public occurrence and session with hierarchical cover media', function (): void {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $event = Event::factory()->create([
        'title' => 'Majlis Pelbagai Tarikh',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay()->setTime(20, 0),
        'ends_at' => now()->addDay()->setTime(23, 0),
    ]);
    $event->addMedia(fakeGeneratedImageUpload('event-cover.jpg', 1600, 900))
        ->toMediaCollection('cover');

    $firstOccurrence = $event->primaryOccurrence;

    expect($firstOccurrence)->not->toBeNull();

    if ($firstOccurrence === null) {
        return;
    }

    $firstOccurrence->addMedia(fakeGeneratedImageUpload('occurrence-cover.jpg', 1600, 900))
        ->toMediaCollection('cover');

    $firstSession = EventSession::query()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $firstOccurrence->id,
        'title' => 'Sesi Dengan Imej Sendiri',
        'slug' => 'sesi-dengan-imej-sendiri',
        'starts_at' => now()->addDay()->setTime(20, 15),
        'ends_at' => now()->addDay()->setTime(21, 0),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => EventSession::PUBLISHED,
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
        'sort_order' => 1,
    ]);
    $firstSession->addMedia(fakeGeneratedImageUpload('session-cover.jpg', 1200, 800))
        ->toMediaCollection('cover');

    $secondOccurrence = EventOccurrence::query()->create([
        'event_id' => $event->id,
        'title' => 'Tarikh Kedua Tanpa Imej',
        'slug' => 'tarikh-kedua-tanpa-imej',
        'starts_at' => now()->addDays(2)->setTime(20, 0),
        'ends_at' => now()->addDays(2)->setTime(22, 0),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => EventOccurrence::PUBLISHED,
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
    ]);
    EventSession::query()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $secondOccurrence->id,
        'title' => 'Sesi Kedua Mewarisi Imej Acara',
        'slug' => 'sesi-kedua-mewarisi-imej-acara',
        'starts_at' => now()->addDays(2)->setTime(20, 15),
        'ends_at' => now()->addDays(2)->setTime(21, 0),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => EventSession::PUBLISHED,
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
        'sort_order' => 1,
    ]);

    expect($firstOccurrence->getMedia('cover'))->toHaveCount(1)
        ->and($firstSession->getMedia('cover'))->toHaveCount(1);

    $response = $this->get(route('events.show', $event));

    $response->assertOk()
        ->assertSee('data-testid="event-occurrence-'.$firstOccurrence->id.'"', false)
        ->assertSee('data-testid="event-occurrence-'.$secondOccurrence->id.'"', false)
        ->assertSee('data-testid="event-card-date-badge"', false)
        ->assertSee('Sesi Dengan Imej Sendiri')
        ->assertSee('Tarikh Kedua Tanpa Imej')
        ->assertDontSee('Majlis lain yang berkaitan')
        ->assertDontSee('data-testid="event-session-'.$firstSession->id.'"', false);

    $this->get(route('events.occurrence', [
        $event,
        PublicScheduleSlug::occurrence(slug: (string) $firstOccurrence->slug, title: $firstOccurrence->title, id: (string) $firstOccurrence->getKey()),
    ]))
        ->assertOk()
        ->assertSee('data-testid="event-session-'.$firstSession->id.'"', false)
        ->assertSee($firstOccurrence->getFirstMedia('cover')?->getAvailableUrl(['banner', 'thumb']), false)
        ->assertSee($firstSession->getFirstMedia('cover')?->getAvailableUrl(['banner', 'thumb']), false);
});

it('keeps event registration available on a multi-date listing', function (): void {
    $event = Event::factory()->create([
        'title' => 'Majlis Pendaftaran Pelbagai Tarikh',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
        'pricing_mode' => 'free',
        'registration_mode' => 'required',
    ]);
    $event->accessPolicy()->delete();
    EventOccurrence::query()->create([
        'event_id' => $event->id,
        'title' => 'Tarikh tambahan',
        'slug' => 'tarikh-tambahan',
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHours(2),
        'timezone' => 'UTC',
        'status' => EventOccurrence::PUBLISHED,
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
    ]);

    $this->get(route('events.show', $event))
        ->assertOk()
        ->assertSee('Tarikh tambahan')
        ->assertSee('data-testid="event-admission-section"', false)
        ->assertSee('href="'.route('events.checkout', ['event' => $event]).'"', false);
});

it('offers attributed sharing on the event and occurrence pages', function (): void {
    $event = Event::factory()->create([
        'title' => 'Majlis Perkongsian',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
    ]);
    $occurrence = $event->primaryOccurrence;
    expect($occurrence)->not->toBeNull();

    $eventUrl = route('events.show', $event);
    $occurrenceUrl = route('events.occurrence', [$event, PublicScheduleSlug::occurrence(slug: (string) $occurrence->slug, title: $occurrence->title, id: (string) $occurrence->getKey())]);

    foreach ([$eventUrl, $occurrenceUrl] as $url) {
        $this->get($url)->assertOk()
            ->assertSee('id="event-share-panel"', false)
            ->assertSee('aria-label="Threads"', false)
            ->assertSee('aria-label="Instagram"', false)
            ->assertSee('aria-label="TikTok"', false)
            ->assertSee('payloadEndpoint', false)
            ->assertSee('href="#event-share-panel"', false)
            ->assertDontSee('data-signal-event="share.modal_opened"', false);
    }
});

it('merges a single occurrence without sessions into the event presentation', function (): void {
    $event = Event::factory()->create([
        'title' => 'Majlis Satu Tarikh',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay()->setTime(20, 0),
        'ends_at' => now()->addDay()->setTime(22, 0),
    ]);
    $event->forceFill(['registration_mode' => null])->save();
    $event->accessPolicy()->delete();

    $this->get(route('events.show', $event))
        ->assertOk()
        ->assertSee('Majlis Satu Tarikh')
        ->assertDontSee('data-testid="event-schedule-section"', false)
        ->assertDontSee('Occurrence 1')
        ->assertDontSee('Tiada sesi berasingan untuk tarikh ini.');
});

it('keeps ticketless event registration available without an access policy', function (): void {
    $event = Event::factory()->create([
        'title' => 'Ticketless Single Date Registration',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'timing_mode' => 'absolute',
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
        'pricing_mode' => 'free',
        'registration_mode' => 'required',
    ]);
    $event->accessPolicy()->delete();

    expect($event->occurrences()->count())->toBe(1);

    $this->get(route('events.show', $event))
        ->assertOk()
        ->assertSee('data-signal-control="register_open"', false)
        ->assertSee('href="'.route('events.checkout', ['event' => $event]).'"', false)
        ->assertDontSee(__('Pilih tiket di atas untuk meneruskan pendaftaran.'));
});

it('merges a single session into a single occurrence without redundant hierarchy labels', function (): void {
    $event = Event::factory()->create([
        'title' => 'Majlis Dengan Satu Program',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay()->setTime(20, 0),
        'ends_at' => now()->addDay()->setTime(22, 0),
    ]);
    $event->forceFill(['registration_mode' => null])->save();
    $event->accessPolicy()->delete();
    $occurrence = $event->primaryOccurrence;

    expect($occurrence)->not->toBeNull();

    if ($occurrence === null) {
        return;
    }

    EventSession::query()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'title' => 'Tadabbur Surah Al-Mulk',
        'slug' => 'tadabbur-surah-al-mulk',
        'summary' => 'Satu-satunya program untuk tarikh ini.',
        'starts_at' => now()->addDay()->setTime(20, 15),
        'ends_at' => now()->addDay()->setTime(21, 45),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => EventSession::PUBLISHED,
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
        'sort_order' => 1,
    ]);

    $this->get(route('events.show', $event))
        ->assertOk()
        ->assertSee('data-testid="event-schedule-section"', false)
        ->assertSee('Tadabbur Surah Al-Mulk')
        ->assertSee('Satu-satunya program untuk tarikh ini.')
        ->assertDontSee('Occurrence 1')
        ->assertDontSee('Sessions');
});

it('renders occurrence and session scoped admission data with conditional seating details', function (): void {
    $event = Event::factory()->create([
        'title' => 'Majlis Dengan Tiket',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay()->setTime(20, 0),
        'ends_at' => now()->addDay()->setTime(22, 0),
    ]);
    $event->forceFill(['registration_mode' => 'required'])->save();
    $event->accessPolicy()->delete();
    $event->accessPolicy()->create([
        'registration_required' => true,
        'approval_required' => true,
        'payment_required' => true,
        'ticket_required' => true,
        'seating_required' => true,
        'walk_in_allowed' => false,
        'capacity' => 100,
        'waitlist_enabled' => true,
    ]);
    $occurrence = $event->primaryOccurrence;

    expect($occurrence)->not->toBeNull();

    if ($occurrence === null) {
        return;
    }

    $occurrence->forceFill(['capacity' => 80])->save();
    $occurrenceTicket = $occurrence->ticketTypes()->create([
        'name' => 'Dewan Utama',
        'code' => 'DEWAN-UTAMA',
        'description' => 'Tempat duduk umum.',
        'access_type' => 'general',
        'seating_mode' => SeatingMode::GeneralAdmission,
        'price' => 2500,
        'currency' => 'MYR',
        'admits_quantity' => 1,
        'min_quantity' => 1,
        'max_quantity' => 4,
        'status' => 'active',
        'visibility' => 'public',
    ]);
    $hiddenTicket = $occurrence->ticketTypes()->create([
        'name' => 'Tiket Tersembunyi',
        'code' => 'HIDDEN',
        'access_type' => 'general',
        'price' => 0,
        'currency' => 'MYR',
        'status' => 'active',
        'visibility' => 'hidden',
    ]);
    $session = EventSession::query()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'title' => 'Sesi Berbayar',
        'slug' => 'sesi-berbayar',
        'starts_at' => now()->addDay()->setTime(20, 15),
        'ends_at' => now()->addDay()->setTime(21, 45),
        'status' => EventSession::PUBLISHED,
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
        'sort_order' => 1,
    ]);
    $sessionTicket = $session->ticketTypes()->create([
        'name' => 'Akses Sesi Khas',
        'code' => 'SESI-KHAS',
        'access_type' => 'general',
        'price' => 0,
        'currency' => 'MYR',
        'admits_quantity' => 2,
        'status' => 'active',
        'visibility' => 'public',
    ]);

    expect($occurrenceTicket->exists)->toBeTrue()
        ->and($hiddenTicket->exists)->toBeTrue()
        ->and($sessionTicket->exists)->toBeTrue();

    $this->get(route('events.show', $event))
        ->assertOk()
        ->assertSee('data-testid="event-admission-section"', false)
        ->assertSee('Dewan Utama')
        ->assertSee('Akses Sesi Khas')
        ->assertSee('General Admission')
        ->assertSee('Untuk')
        ->assertSee('80')
        ->assertSee('data-testid="event-seating-section"', false)
        ->assertSee('Pembelian tiket dalam talian belum tersedia')
        ->assertDontSee('Tiket Tersembunyi');
});

it('does not render private or draft schedule records on public event pages', function (): void {
    $event = Event::factory()->create([
        'title' => 'Jadual Awam Sahaja',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay()->setTime(20, 0),
        'ends_at' => now()->addDay()->setTime(22, 0),
        'timing_mode' => TimingMode::Absolute->value,
    ]);
    $occurrence = $event->primaryOccurrence;

    expect($occurrence)->not->toBeNull();

    if ($occurrence === null) {
        return;
    }

    EventSession::query()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'title' => 'Sesi Awam',
        'slug' => 'sesi-awam',
        'starts_at' => now()->addDay()->setTime(20, 0),
        'ends_at' => now()->addDay()->setTime(21, 0),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => EventSession::PUBLISHED,
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
        'sort_order' => 1,
    ]);

    EventSession::query()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'title' => 'Sesi Rahsia',
        'slug' => 'sesi-rahsia',
        'starts_at' => now()->addDay()->setTime(21, 0),
        'ends_at' => now()->addDay()->setTime(22, 0),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => EventSession::DRAFT,
        'visibility' => 'private',
        'delivery_mode' => 'in_person',
        'sort_order' => 2,
    ]);

    EventOccurrence::query()->create([
        'event_id' => $event->id,
        'title' => 'Occurrence Rahsia',
        'slug' => 'occurrence-rahsia',
        'starts_at' => now()->addDays(2)->setTime(20, 0),
        'ends_at' => now()->addDays(2)->setTime(22, 0),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => EventOccurrence::DRAFT,
        'visibility' => 'private',
        'delivery_mode' => 'in_person',
    ]);

    $this->get(route('events.show', $event))
        ->assertOk()
        ->assertSee('Sesi Awam')
        ->assertDontSee('Sesi Rahsia')
        ->assertDontSee('Occurrence Rahsia');
});

describe('Event Show Page Location & Contact Info', function () {
    it('hides the about section when the event has no description or tags', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
            'description' => ['html' => '<p><br></p>'],
        ]);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertDontSee(__('About this Event'));
    });

    it('renders a single reference material card at full width', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
        ]);

        $author = Person::factory()->create([
            'name' => 'Imam al-Nawawi',
            'status' => 'verified',
        ]);

        $reference = Reference::factory()->withAuthors([(string) $author->getKey()])->create([
            'title' => 'Matan Al-Arbain',
        ]);

        $event->references()->attach($reference->id);

        $response = $this->get(route('events.show', $event));

        $response->assertOk()
            ->assertSee(__('References'))
            ->assertSee('Matan Al-Arbain')
            ->assertSee('Imam al-Nawawi')
            ->assertSee('class="grid gap-5"', false)
            ->assertDontSee('class="grid gap-5 sm:grid-cols-2"', false);
    });

    it('renders the reference subtitle before the location chip in the hero', function () {
        $venue = Venue::factory()->create([
            'name' => 'Masjid Al-Hidayah',
        ]);

        $reference = Reference::factory()->create([
            'title' => 'Al-Hikam',
            'type' => ReferenceType::Book->value,
        ]);

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
            'default_venue_id' => $venue->id,
            'delivery_mode' => EventFormat::InPerson,
        ]);

        $event->references()->attach($reference->id);

        $response = $this->get(route('events.show', $event));

        $response->assertOk()
            ->assertSee(__('References'))
            ->assertSee('Al-Hikam');

        $html = (string) $response->getContent();

        expect(strpos($html, 'data-testid="event-hero-reference"'))
            ->toBeLessThan(strpos($html, 'data-testid="event-hero-location"'));
    });

    it('renders the references section before the location section in the main content', function () {
        $venue = Venue::factory()->create([
            'name' => 'Masjid Al-Hidayah',
        ]);

        $venue->addMedia(UploadedFile::fake()->image('venue-cover.jpg', 1600, 900))
            ->toMediaCollection('cover');

        $reference = Reference::factory()->create([
            'title' => 'Al-Hikam',
        ]);

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
            'default_venue_id' => $venue->id,
        ]);

        $event->references()->attach($reference->id);

        $response = $this->get(route('events.show', $event));

        $response->assertOk()
            ->assertSee(__('References'))
            ->assertSee(__('Location'));

        $html = (string) $response->getContent();

        expect(strpos($html, 'data-testid="event-detail-references-section"'))
            ->toBeLessThan(strpos($html, 'data-testid="event-detail-location-section"'));
    });

    it('renders reference cover images in the occurrence references section', function () {
        Storage::fake('public');
        config()->set('media-library.disk_name', 'public');

        $reference = Reference::factory()->create(['title' => 'Al-Hikam']);
        $reference->addMedia(fakeGeneratedImageUpload('al-hikam-cover.jpg', 1080, 1440))
            ->toMediaCollection('front_cover');

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
        ]);
        $event->references()->attach($reference->id);

        $coverUrl = $reference->getFirstMediaUrl('front_cover', 'thumb')
            ?: $reference->getFirstMediaUrl('front_cover');

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee($coverUrl);
    });

    it('does not use person images as hero background when location media is missing', function () {
        $person = Person::factory()->create();
        $person->addMedia(UploadedFile::fake()->image('person-avatar.jpg', 800, 800))
            ->toMediaCollection('avatar');

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
            'institution_id' => null,
            'default_venue_id' => null,
        ]);
        OwnerContext::withOwner(null, fn () => $event->setPrimaryOrganizer($person));

        $event->persons()->attach($person->id);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertDontSee('data-testid="event-hero-media"', false);
    });

    it('uses event cover as the hero background when available', function () {
        Storage::fake('public');
        config()->set('media-library.disk_name', 'public');

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
            'institution_id' => null,
            'default_venue_id' => null,
        ]);

        $event->addMedia(fakeGeneratedImageUpload('event-cover-hero.jpg', 1600, 900))
            ->toMediaCollection('cover');

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('data-testid="event-hero-media"', false)
            ->assertSee($event->getFirstMedia('cover')?->getAvailableUrl(['banner', 'thumb']), false);
    });

    it('displays full venue address on the event page', function () {
        $venue = Venue::factory()->create();
        $address = $venue->primaryAddress();

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
            'default_venue_id' => $venue->id,
        ]);

        $response = $this->get(route('events.show', $event));
        $response->assertOk();

        if (filled($address?->line1)) {
            $response->assertSee($address->line1);
        }

        if (filled($address?->postcode)) {
            $response->assertSee($address->postcode);
        }
    });

    it('shows the venue image in the occurrence place card, falling back to the venue placeholder', function () {
        Storage::fake('public');
        config()->set('media-library.disk_name', 'public');

        $venue = Venue::factory()->create();

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
            'institution_id' => null,
            'default_venue_id' => $venue->id,
        ]);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee(asset('images/placeholders/venue.png'), false);

        $venue->addMedia(fakeGeneratedImageUpload('venue-main.jpg', 1600, 900))
            ->toMediaCollection('main');

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee($venue->getFirstMedia('main')?->getAvailableUrl(['thumb']), false)
            ->assertDontSee(asset('images/placeholders/venue.png'), false);
    });

    it('falls back to the institution placeholder when the institution is the place', function () {
        Storage::fake('public');
        config()->set('media-library.disk_name', 'public');

        $institution = Institution::factory()->create();

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
            'institution_id' => $institution->id,
            'default_venue_id' => null,
        ]);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee(asset('images/placeholders/institution-v2.png'), false);
    });

    it('displays google maps navigation buttons when coordinates exist', function () {
        $venue = Venue::factory()->create();

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
            'default_venue_id' => $venue->id,
        ]);

        $event->syncLocation((string) $venue->getKey());

        $response = $this->get(route('events.show', $event));
        $response->assertOk();
        $response->assertSee('Google Maps');
    });

    it('uses a public google maps embed on event show pages instead of platform api urls', function () {
        config()->set('services.google.maps_api_key', 'test-maps-key');

        $venue = Venue::factory()->create();
        $venue->primaryAddress()?->update([
            'line1' => 'Persiaran Masjid',
            'google_maps_url' => 'https://www.google.com/maps/search/?api=1&query=3.139%2C101.6869&query_place_id=place_123',
            'latitude' => 3.139,
            'longitude' => 101.6869,
        ]);

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
            'default_venue_id' => $venue->id,
        ]);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('https://www.google.com/maps?q=3.139%2C101.6869&amp;output=embed', false)
            ->assertDontSee('https://www.google.com/maps/embed/v1/place?key=', false)
            ->assertDontSee('https://maps.googleapis.com/maps/api/staticmap', false);
    });

    it('displays institution contact info on event page', function () {
        $institution = Institution::factory()->create();
        $emailContact = $institution->contactMethods()->where('type', ContactMethodType::Email->value)->first();
        $phoneContact = $institution->contactMethods()->where('type', ContactMethodType::Phone->value)->first();

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
            'institution_id' => $institution->id,
        ]);

        $response = $this->get(route('events.show', $event));
        $response->assertOk();

        if ($emailContact) {
            $response->assertSee($emailContact->value);
        }
        if ($phoneContact) {
            $response->assertSee($phoneContact->value);
        }
    });

    it('hides duplicated state for kuala lumpur putrajaya and labuan in location display', function () {
        $venue = Venue::factory()->create([
            'name' => 'Dewan Utama KL',
        ]);

        $venue->primaryAddress()?->update([
            'city' => 'Setiawangsa',
            'state' => 'Kuala Lumpur',
        ]);

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
            'default_venue_id' => $venue->id,
        ]);

        $this->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('Dewan Utama KL')
            ->assertDontSee('Kuala Lumpur, Kuala Lumpur');
    });
});

describe('Event Show Page Speaker Portraits', function () {
    it('renders speaker portraits from the profile collection and never falls back to the avatar', function () {
        Storage::fake('public');
        config()->set('media-library.disk_name', 'public');

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
        ]);

        $person = Person::factory()->create(['name' => 'Ustaz Potret Profil']);
        $person->addMedia(fakeGeneratedImageUpload('speaker-avatar.jpg', 600, 600))
            ->toMediaCollection('avatar');
        $profile = $person->addMedia(fakeGeneratedImageUpload('speaker-profile.jpg', 900, 1200))
            ->toMediaCollection('profile');

        $avatarOnlyPerson = Person::factory()->create(['name' => 'Ustaz Avatar Sahaja']);
        $avatarOnlyPerson->addMedia(fakeGeneratedImageUpload('speaker-avatar-only.jpg', 600, 600))
            ->toMediaCollection('avatar');

        $event->persons()->attach($person->id, ['visibility' => 'public']);
        $event->persons()->attach($avatarOnlyPerson->id, ['visibility' => 'public']);

        $html = (string) $this->get(route('events.show', $event))->assertOk()->getContent();

        preg_match('/<section id="penceramah".*?<\/section>/s', $html, $matches);
        $section = $matches[0] ?? '';

        expect($section)
            ->toContain('Ustaz Avatar Sahaja')
            ->toContain($profile->refresh()->getAvailableUrl(['profile_thumb']))
            ->not->toContain('/avatar/');
    });
});

it('denies event Livewire actions after public visibility is revoked', function (): void {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
    ]);

    $component = Livewire::test('pages.events.show', ['event' => $event])->assertStatus(200);
    $event->updateQuietly(['visibility' => 'private']);

    $component->call('toggleGoing')->assertStatus(404);
});
