<?php

use AIArmada\Events\Features\Catalog\Actions\CreateEventOccurrenceAction;
use AIArmada\Events\Features\Catalog\Models\EventLink;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use AIArmada\Events\Features\Venues\Models\VenueSpace;
use App\Features\Events\EntryPoints\Http\Data\EventPayloadData;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Support/EventSearchFixtures.php';

describe('Event Detail Page', function () {
    beforeEach(function () {
        app()->setLocale('en');
    });

    it('displays event details', function () {
        $event = Event::factory()->create([
            'title' => 'My Amazing Event',
            'description' => 'This is the description',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSee('My Amazing Event')
            ->assertSee('This is the description')
            ->assertSee('og:title', false)
            ->assertDontSee('data-testid="event-status-notice"', false);
    });

    it('shows pending events on detail page with warning banner', function (string $locale, string $label, bool $multipleDates) {
        app()->setLocale($locale);

        $event = Event::factory()->create([
            'title' => 'Pending Detail Event',
            'status' => 'pending',
            'visibility' => 'public',
        ]);

        if ($multipleDates) {
            app(CreateEventOccurrenceAction::class)->handle($event, [
                'title' => 'Second public date',
                'starts_at' => now()->addDays(2),
                'status' => 'scheduled',
                'visibility' => 'public',
            ]);
        }

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSee('Pending Detail Event')
            ->assertSee('data-testid="event-status-notice"', false)
            ->assertSeeText($label);
    })->with(['single English' => ['en', 'Pending Approval', false], 'single Malay' => ['ms', 'Menunggu Kelulusan', false], 'overview English' => ['en', 'Pending Approval', true]]);

    it('shows cancelled events on detail page with cancellation banner', function (string $locale, string $label, bool $multipleDates) {
        app()->setLocale($locale);

        $event = Event::factory()->create([
            'title' => 'Cancelled Detail Event',
            'status' => 'cancelled',
            'visibility' => 'public',
        ]);

        if ($multipleDates) {
            app(CreateEventOccurrenceAction::class)->handle($event, [
                'title' => 'Second public date',
                'starts_at' => now()->addDays(2),
                'status' => 'scheduled',
                'visibility' => 'public',
            ]);
        }

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSee('Cancelled Detail Event')
            ->assertSee('data-testid="event-status-notice"', false)
            ->assertSeeText($label)
            ->assertSee('https://schema.org/EventCancelled');
    })->with(['single English' => ['en', 'Cancelled', false], 'single Malay' => ['ms', 'Dibatalkan', false], 'overview English' => ['en', 'Cancelled', true]]);

    it('shows 404 for draft events', function () {
        $event = Event::factory()->create([
            'status' => 'draft',
            'visibility' => 'public',
        ]);

        $response = $this->get(eventShowUrl($event));

        $response->assertNotFound();
    });

    it('shows 404 for private events', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'private',
            'published_at' => now(),
        ]);

        $response = $this->get(eventShowUrl($event));

        $response->assertNotFound();
    });

    it('does not expose restricted links through public event projections', function (): void {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'delivery_mode' => 'in_person',
            'published_at' => now(),
        ]);

        $private = EventLink::factory()->create([
            'event_id' => $event->getKey(),
            'link_type' => 'streaming',
            'visibility' => 'private',
            'url' => 'https://example.test/private-stream-token',
        ]);

        $event->unsetRelation('links');

        expect($event->live_url)->toBeNull()
            ->and($event->load('links')->live_url)->toBeNull();

        $event->update(['live_url' => 'https://example.test/public-stream']);
        $event->refresh();

        expect($event->live_url)->toBe('https://example.test/public-stream')
            ->and($private->refresh()->visibility)->toBe('private');

        $this->get(eventShowUrl($event))->assertOk()->assertDontSee('private-stream-token');

        $event->update(['live_url' => null]);

        expect($event->refresh()->live_url)->toBeNull()
            ->and($private->refresh()->url)->toBe('https://example.test/private-stream-token');
    });

    it('includes JSON-LD structured data', function () {
        $event = Event::factory()->create([
            'title' => 'SEO Test Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSee('application/ld+json', false);
    });

    it('displays persons', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $personOne = Person::factory()->create([
            'name' => 'Ustaz Person One',
            'status' => 'verified',
        ]);

        $personTwo = Person::factory()->create([
            'name' => 'Ustaz Person Two',
            'status' => 'verified',
        ]);

        $event->persons()->attach($personOne->id, ['visibility' => 'public']);
        $event->persons()->attach($personTwo->id, ['visibility' => 'public']);

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSee('Speakers')
            ->assertSee('Ustaz Person One')
            ->assertSee('Ustaz Person Two');
    });

    it('displays the gallery and uploaded images when gallery media exists', function () {
        Storage::fake('public');
        config()->set('media-library.disk_name', 'public');

        $event = Event::factory()->create([
            'title' => 'Gallery Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $firstImage = $event->addMedia(UploadedFile::fake()->image('gallery-1.jpg', 1200, 800))
            ->toMediaCollection('gallery');
        $secondImage = $event->addMedia(UploadedFile::fake()->image('gallery-2.jpg', 1200, 800))
            ->toMediaCollection('gallery');

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSee('id="shared-event-gallery-title"', false)
            ->assertSeeText('Gallery')
            ->assertSee('src="'.$firstImage->refresh()->getAvailableUrl(['thumb']).'"', false)
            ->assertSee('src="'.$secondImage->refresh()->getAvailableUrl(['thumb']).'"', false);
    });

    it('displays related events section', function () {
        $institution = Institution::factory()->create();
        $sharedTerm = EventTerm::factory()->create([
            'event_taxonomy_id' => EventTaxonomy::factory()->create(['code' => 'discipline', 'is_active' => true])->id,
            'is_active' => true,
        ]);

        $event = Event::factory()->for($institution)->create([
            'title' => 'Main Related Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDay(),
        ]);
        attachTermToEventForTest($event, $sharedTerm);

        Event::factory()->for($institution)->create([
            'title' => 'Institution Related Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        $tagRelatedEvent = Event::factory()->create([
            'title' => 'Tag Related Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(3),
        ]);
        attachTermToEventForTest($tagRelatedEvent, $sharedTerm);

        Event::factory()->create([
            'title' => 'Private Hidden Event',
            'status' => 'approved',
            'visibility' => 'private',
            'published_at' => now(),
            'starts_at' => now()->addDays(4),
        ]);

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSee('Main Related Event')
            ->assertDontSee('Private Hidden Event');
    });

    it('renders the event share dialog and copy-link action', function () {
        $event = Event::factory()->create([
            'title' => 'Shareable Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSee('role="dialog"', false)
            ->assertSee('aria-label="Kongsi majlis"', false)
            ->assertSee('Copy Link')
            ->assertSee('@click="copyLink()"', false);
    });

    it('never exposes nonpublic venue space names on event detail pages or API payloads', function () {
        $institution = Institution::factory()->create();
        $venue = Venue::factory()->create(['name' => 'Visible Detail Venue']);
        $publicSpace = VenueSpace::factory()->create([
            'venue_id' => $venue->getKey(),
            'name' => 'Dewan Awam',
            'visibility' => 'public',
            'status' => 'active',
        ]);
        $institutionSpace = VenueSpace::factory()->create([
            'venue_id' => null,
            'name' => 'Dewan Awam',
            'visibility' => 'public',
            'status' => 'active',
        ]);

        $event = Event::factory()->create([
            'title' => 'Public Space Event',
            'institution_id' => $institution->getKey(),
            'default_venue_id' => $venue->getKey(),
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHour(),
        ]);
        $event->syncLocation((string) $venue->getKey(), [(string) $publicSpace->getKey()]);

        $this->get(eventShowUrl($event))
            ->assertOk()
            ->assertSee('Visible Detail Venue')
            ->assertSee('Dewan Awam');

        $publicPayload = EventPayloadData::fromModel($event->fresh(['institution']))->toArray();
        expect(data_get($publicPayload, 'venue_space.name'))->toBe('Dewan Awam');

        $institutionEvent = Event::factory()->create([
            'title' => 'Public Institution Space Event',
            'institution_id' => $institution->getKey(),
            'default_venue_id' => null,
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHour(),
        ]);
        $institutionEvent->syncLocation(null, [(string) $institutionSpace->getKey()]);

        $institutionPayload = EventPayloadData::fromModel($institutionEvent->fresh(['institution']))->toArray();
        expect(data_get($institutionPayload, 'institution_space.name'))->toBe('Dewan Awam');

        $nonpublicSpaces = [
            VenueSpace::factory()->create(['venue_id' => $venue->getKey(), 'name' => 'Dewan Rahsia', 'visibility' => 'private', 'status' => 'active']),
            VenueSpace::factory()->create(['venue_id' => $venue->getKey(), 'name' => 'Dewan Tersenarai', 'visibility' => 'unlisted', 'status' => 'active']),
            VenueSpace::factory()->create(['venue_id' => $venue->getKey(), 'name' => 'Dewan Tidak Aktif', 'visibility' => 'public', 'status' => 'inactive']),
        ];

        foreach ($nonpublicSpaces as $index => $space) {
            $hiddenEvent = Event::factory()->create([
                'title' => 'Hidden Space Event '.($index + 1),
                'institution_id' => $institution->getKey(),
                'default_venue_id' => $venue->getKey(),
                'status' => 'approved',
                'visibility' => 'public',
                'published_at' => now()->subDay(),
                'starts_at' => now()->addDay(),
                'ends_at' => now()->addDay()->addHour(),
            ]);
            $hiddenEvent->syncLocation((string) $venue->getKey(), [(string) $space->getKey()]);

            $this->get(eventShowUrl($hiddenEvent))
                ->assertOk()
                ->assertSee('Visible Detail Venue')
                ->assertDontSee($space->name);

            $payload = EventPayloadData::fromModel($hiddenEvent->fresh(['institution']))->toArray();
            expect(data_get($payload, 'venue_space'))->toBeNull()
                ->and(data_get($payload, 'institution_space'))->toBeNull();
        }

        $hiddenInstitutionSpace = VenueSpace::factory()->create([
            'venue_id' => null,
            'name' => 'Dewan Rahsia Institusi',
            'visibility' => 'private',
            'status' => 'active',
        ]);

        $hiddenInstitutionEvent = Event::factory()->create([
            'title' => 'Hidden Institution Space Event',
            'institution_id' => $institution->getKey(),
            'default_venue_id' => null,
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHour(),
        ]);
        $hiddenInstitutionEvent->syncLocation(null, [(string) $hiddenInstitutionSpace->getKey()]);

        $this->get(eventShowUrl($hiddenInstitutionEvent))
            ->assertOk()
            ->assertDontSee($hiddenInstitutionSpace->name);

        $hiddenInstitutionPayload = EventPayloadData::fromModel($hiddenInstitutionEvent->fresh(['institution']))->toArray();
        expect(data_get($hiddenInstitutionPayload, 'institution_space'))->toBeNull();
    });
});
