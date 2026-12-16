<?php

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Data\RegistrationMode;
use AIArmada\Signals\Features\Ingestion\Api\ConsentAdministration;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\SignalsServiceProvider;
use App\Features\Events\Models\Event;
use App\Features\Places\Models\Venue;
use App\Features\ShareTracking\Api\Data\ShareSubject;
use App\Features\ShareTracking\Api\Enums\ShareSubjectType;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeType;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Models\User;
use App\Shared\ShareTracking\ShareRequestContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

function grantSignalsTestConsent(TrackedProperty $property, array $purposes = ['analytics']): string
{
    return OwnerContext::withOwner(null, fn (): string => app(ConsentAdministration::class)->grant(
        $property->id,
        (string) Str::uuid7(),
        $purposes,
        CarbonImmutable::now()->addDay(),
    ));
}

it('registers the signals package migrations with the application', function () {
    $provider = new SignalsServiceProvider(app());
    $provider->register();

    $reflection = new ReflectionProperty($provider, 'package');

    $package = $reflection->getValue($provider);

    expect($package->runsMigrations)->toBeTrue()
        ->and($package->discoversMigrations)->toBeTrue();
});

it('resolves the default tracked property', function () {
    $trackedProperty = TrackedProperty::query()->first();

    expect($trackedProperty)->not->toBeNull()
        ->and(app('router')->has('signals.tracker.script'))->toBeTrue();

    $default = TrackedProperty::query()
        ->withoutOwnerScope()
        ->whereNull('owner_type')
        ->whereNull('owner_id')
        ->where('slug', (string) config('signals.integrations.browser.tracked_property.slug', 'ilmu360'))
        ->first();

    expect($default)->not->toBeNull()
        ->and($default?->write_key)->toBe((string) $trackedProperty?->write_key);
});

it('renders the inline signal event hooks used by the package tracker', function () {
    $this->get(route('home'))->assertSuccessful()->assertDontSee('data-signals-tracker', false);
    $response = $this->post(route('signals.consent.show'), ['decision' => 'allow'])->assertRedirect();
    $cookie = collect($response->headers->getCookies())->first(fn ($cookie): bool => str_starts_with($cookie->getName(), 'signals_consent_'));
    expect($cookie)->not->toBeNull();
    $this->withCookie($cookie->getName(), $response->getCookie($cookie->getName())->getValue());

    $this->get(route('home'))
        ->assertSuccessful()
        ->assertSee('data-signals-tracker', false)
        ->assertSee('/api/v1/signals/collect/browser-batch', false)
        ->assertSee('data-signal-submit-event="search.submitted"', false)
        ->assertSee('data-signal-event="search.nearby_requested"', false)
        ->assertSee('data-signal-event="filter.quick_selected"', false)
        ->assertSee('data-signal-event="submission.event_start_clicked"', false);

    $this->get(route('events.index'))
        ->assertSuccessful()
        ->assertSee('data-signal-change-event="filter.changed"', false)
        ->assertSee('data-signal-event="search.nearby_requested"', false);

    // The sort control lives inside the filter form, which is mounted lazily
    // when the panel opens; the tracker binds via document-level delegation.
    $this->get(route('events.index', ['filters_panel' => 'open']))
        ->assertSuccessful()
        ->assertSee('data-signal-change-event="filter.sort_changed"', false);
});

it('serves the native versioned tracker bundle with conditional cache validation', function (): void {
    $url = route('signals.tracker.script');
    $response = $this->get($url)->assertOk()
        ->assertHeader('Content-Type', 'application/javascript; charset=UTF-8');

    $script = (string) $response->getContent();
    $digest = hash('sha256', $script);
    $etag = '"'.$digest.'"';

    $response->assertHeader('ETag', $etag);

    $this->get(route('signals.tracker.script', ['v' => substr($digest, 0, 16)]))
        ->assertOk()
        ->assertHeader('ETag', $etag)
        ->assertHeader('Cache-Control', 'immutable, max-age=86400, public');

    $this->withHeader('If-None-Match', $etag)->get($url)->assertStatus(304)
        ->assertHeader('ETag', $etag);
});

it('renders event detail conversion tracking hooks', function () {
    $venue = Venue::factory()->create();
    $event = Event::factory()->create([
        'delivery_mode' => 'hybrid',
        'institution_id' => null,
        'default_venue_id' => $venue->getKey(),
        'live_url' => 'https://example.test/live',
        'starts_at' => now()->addWeek(),
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
    ]);
    $event->syncLocation((string) $venue->getKey());

    // The check-in hook only renders for events with registration, which
    // the factory draws for 30% of events. Pin it so this test is not a
    // lottery ticket.
    $event->forceFill(['registration_mode' => RegistrationMode::Required->value])->save();
    $event->accessPolicy()->create([
        'registration_required' => true,
        'capacity' => 100,
        'walk_in_allowed' => false,
        'opens_at' => now()->subDay(),
        'closes_at' => now()->addDays(6),
    ]);

    $this->get(route('events.show', $event))
        ->assertSuccessful()
        ->assertSee('data-signal-event="engagement.event_going_clicked"', false)
        ->assertSee('data-signal-event="engagement.event_save_clicked"', false)
        ->assertSee('data-signal-event="engagement.event_check_in_clicked"', false)
        ->assertSee('href="#event-share-panel"', false)
        ->assertDontSee('data-signal-event="share.modal_opened"', false)
        ->assertSee('data-signal-event="share.provider_clicked"', false)
        ->assertSee('data-signal-event="navigation.external_link_clicked"', false);
});

it('accepts signals page view ingestion for the default tracked property', function () {
    $trackedProperty = TrackedProperty::query()->firstOrFail();
    expect(app('router')->has('signals.collect.pageview'))->toBeTrue();

    $payload = [
        'write_key' => $trackedProperty->write_key,
        'session_identifier' => 'session-test-1',
        'path' => '/majlis',
        'url' => url('/majlis'),
        'title' => 'Majlis',
    ];
    $this->postJson('/api/v1/signals/collect/pageview', $payload)->assertForbidden();
    $this->postJson('/api/v1/signals/collect/pageview', [
        ...$payload,
        'consent_token' => grantSignalsTestConsent($trackedProperty),
    ])->assertAccepted();

    expect(SignalEvent::query()
        ->where('tracked_property_id', $trackedProperty->id)
        ->where('event_name', 'page_view')
        ->count())->toBe(1);
});

it('records authoritative share outcomes without writing unread share-fact telemetry to signals', function () {
    $sharer = User::factory()->create();
    $visitor = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);
    $shareService = app(AffiliatesShareTrackingService::class);
    $sharedUrl = $shareService->attributedUrl($sharer, route('events.show', $event), $event->title);

    $landingResponse = $this->followingRedirects()->get($sharedUrl);
    $cookie = $landingResponse->getCookie(config('share-tracking.cookie.name'));

    expect($cookie)->not->toBeNull();

    $request = Request::create(route('events.show', $event), 'GET');
    $request->cookies->set((string) config('share-tracking.cookie.name'), (string) $cookie?->getValue());
    $request->setUserResolver(fn (): User => $visitor);

    $businessKey = ShareOutcomeBusinessKey::eventSave((string) Str::uuid());

    $outcome = $shareService->recordOutcome(
        ShareOutcomeType::EventSave,
        $businessKey,
        ShareSubject::for(ShareSubjectType::Event->value, (string) $event->getKey(), (string) $event->title),
        $visitor,
        ShareRequestContext::fromRequest($request),
    );

    expect($outcome)->not->toBeNull()
        ->and($outcome?->outcomeType)->toBe(ShareOutcomeType::EventSave->value);

    $this->assertDatabaseHas('affiliate_conversions', [
        'conversion_type' => ShareOutcomeType::EventSave->value,
        'external_reference' => $businessKey,
    ]);

    // Share facts have zero blind Signals producers until the named
    // producer and its real reader ship together.
    expect(SignalEvent::query()->where('event_name', 'affiliate.attributed')->exists())->toBeFalse();
    expect(SignalEvent::query()->where('event_name', 'affiliate.conversion.recorded')->exists())->toBeFalse();
});

it('records authoritative share outcomes when signals delivery is unavailable', function () {
    TrackedProperty::query()->delete();

    $sharer = User::factory()->create();
    $visitor = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);
    $shareService = app(AffiliatesShareTrackingService::class);
    $sharedUrl = $shareService->attributedUrl($sharer, route('events.show', $event), $event->title);

    $landingResponse = $this->followingRedirects()->get($sharedUrl);
    $cookie = $landingResponse->getCookie(config('share-tracking.cookie.name'));

    expect($cookie)->not->toBeNull();

    $request = Request::create(route('events.show', $event), 'GET');
    $request->cookies->set((string) config('share-tracking.cookie.name'), (string) $cookie?->getValue());
    $request->setUserResolver(fn (): User => $visitor);

    $businessKey = ShareOutcomeBusinessKey::eventSave((string) Str::uuid());

    $outcome = $shareService->recordOutcome(
        ShareOutcomeType::EventSave,
        $businessKey,
        ShareSubject::for(ShareSubjectType::Event->value, (string) $event->getKey(), (string) $event->title),
        $visitor,
        ShareRequestContext::fromRequest($request),
    );

    expect($outcome)->not->toBeNull()
        ->and($outcome?->outcomeType)->toBe(ShareOutcomeType::EventSave->value);

    $this->assertDatabaseHas('affiliate_conversions', [
        'conversion_type' => ShareOutcomeType::EventSave->value,
        'external_reference' => $businessKey,
    ]);
});

it('accepts signals identity ingestion for the default tracked property', function () {
    $trackedProperty = TrackedProperty::query()->firstOrFail();

    $payload = [
        'write_key' => $trackedProperty->write_key,
        'external_id' => 'user-ext-1',
        'email' => 'signals-identify@example.test',
    ];
    $this->postJson('/api/v1/signals/collect/identify', $payload, ['Origin' => url('/')])->assertForbidden();
    $this->postJson('/api/v1/signals/collect/identify', [
        ...$payload,
        'consent_token' => grantSignalsTestConsent($trackedProperty, ['analytics', 'identity_linkage']),
    ], ['Origin' => url('/')])->assertAccepted()
        ->assertJsonPath('status', 'ok');

    expect(SignalIdentity::query()
        ->where('tracked_property_id', $trackedProperty->id)
        ->where('external_id', 'user-ext-1')
        ->exists())->toBeTrue();
});

it('captures signals geolocation only when enabled and explicitly consented for a known session', function () {
    $trackedProperty = TrackedProperty::query()->firstOrFail();
    $token = grantSignalsTestConsent($trackedProperty, ['analytics', 'precise_location']);

    $this->postJson('/api/v1/signals/collect/pageview', [
        'consent_token' => $token,
        'write_key' => $trackedProperty->write_key,
        'session_identifier' => 'session-geo-1',
        'path' => '/majlis',
        'url' => url('/majlis'),
        'title' => 'Majlis',
    ])->assertAccepted();

    $geo = [
        'write_key' => $trackedProperty->write_key,
        'consent_token' => $token,
        'session_identifier' => 'session-geo-1',
        'latitude' => 3.139,
        'longitude' => 101.6869,
        'accuracy' => 25,
    ];
    $this->postJson('/api/v1/signals/collect/geo', $geo, ['Origin' => url('/')])->assertAccepted();
    expect(SignalSession::query()->where('session_identifier', 'session-geo-1')->firstOrFail()->latitude)->toBeNull();

    config()->set('signals.features.geolocation.enabled', true);
    $this->postJson('/api/v1/signals/collect/geo', $geo, ['Origin' => url('/')])->assertAccepted()
        ->assertJsonPath('status', 'ok');

    $session = SignalSession::query()->where('session_identifier', 'session-geo-1')->firstOrFail();

    expect((float) $session->latitude)->toEqual(3.139)
        ->and((float) $session->longitude)->toEqual(101.6869)
        ->and($session->geolocation_source)->toBe('browser');
});

it('accepts signed trusted server outcomes', function () {
    $trackedProperty = TrackedProperty::query()->firstOrFail();
    config()->set('signals.ingestion.trusted.secret', 'test-trusted-secret');

    $payload = [
        'write_key' => $trackedProperty->write_key,
        'consent_token' => grantSignalsTestConsent($trackedProperty),
        'event_name' => 'purchase.completed',
        'event_category' => 'conversion',
        'idempotency_key' => 'test-outcome-1',
        'transaction_id' => 'txn-1',
        'revenue_minor' => 1999,
        'currency' => 'MYR',
    ];
    $content = (string) json_encode($payload);
    $timestamp = (string) time();
    $signature = hash_hmac('sha256', $timestamp.'.'.$content, 'test-trusted-secret');

    $response = $this->call('POST', '/api/v1/signals/collect/server-outcome', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X-Signals-Timestamp' => $timestamp,
        'HTTP_X-Signals-Signature' => 'sha256='.$signature,
    ], $content);

    $response->assertAccepted();

    expect(SignalEvent::query()
        ->where('event_name', 'purchase.completed')
        ->where('tracked_property_id', $trackedProperty->id)
        ->exists())->toBeTrue();
});
