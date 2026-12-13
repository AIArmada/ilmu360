<?php

use AIArmada\Communications\Enums\NotificationFamily;
use AIArmada\Communications\Enums\NotificationPriority;
use AIArmada\Communications\Enums\NotificationTrigger;
use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use AIArmada\Events\Data\EventVisibility;
use AIArmada\Signals\Features\Ingestion\Api\SignalIngestion;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use App\Features\Communications\EntryPoints\Livewire\NotificationsIndex;
use App\Features\Events\Models\Event;
use App\Features\Identity\EntryPoints\Fortify\CreateNewUser;
use App\Features\Identity\EntryPoints\Fortify\ResetUserPassword;
use App\Models\User;
use App\Platform\Telemetry\ProductSignalProperties;
use Database\Factories\SavedSearchFactory;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\Support\SignalsConsentFixture;

it('allowlists product signal properties and drops sensitive search input', function () {
    $properties = app(ProductSignalProperties::class)->normalize('search.executed', [
        'surface' => 'public.events',
        'query' => 'member@example.com',
        'result_count' => 3,
        'secret_internal_flag' => true,
    ]);

    expect($properties)
        ->toBe(['surface' => 'public.events', 'result_count' => 3])
        ->not->toHaveKey('query')
        ->not->toHaveKey('secret_internal_flag');
});

it('resolves product signal schemas from feature contributors', function (): void {
    $registry = app(ProductSignalProperties::class);

    expect($registry->allowedProperties('auth.login'))->toEqualCanonicalizing(['method', 'created_account'])
        ->and($registry->allowedProperties('rewards.program_enrolled'))->toEqualCanonicalizing(['program_id', 'program_family', 'enrollment_id', 'surface'])
        ->and($registry->allowedProperties('referrals.invite_created'))->toEqualCanonicalizing(['program_id', 'invite_id', 'surface'])
        ->and($registry->allowedProperties('notification.read_all'))->toEqualCanonicalizing(['updated_count'])
        ->and($registry->allowedProperties('admin.institution_facilities.updated'))->toEqualCanonicalizing(['institution_id', 'changed_codes', 'enabled_count', 'disabled_count', 'cleared'])
        ->and($registry->allowedProperties('moderation.event.occurrence_approved'))->toEqualCanonicalizing([
            'event_id', 'event_occurrence_id', 'submission_id', 'moderation_action',
            'previous_status', 'current_status', 'moderator_id', 'reason_code', 'has_note',
        ])
        ->and($registry->allowedProperties('moderation.event.approved'))->toEqualCanonicalizing([
            'event_id', 'moderation_action', 'previous_status', 'current_status',
            'moderator_id', 'reason_code', 'has_note',
        ])
        ->and($registry->allowedProperties('unknown.event'))->toBeEmpty();
});

it('records a signals event for successful password login', function () {
    SignalsConsentFixture::grant(['analytics', 'identity_linkage']);

    $user = User::factory()->create();

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect('/dashboard');

    $event = SignalEvent::query()->where('event_name', 'auth.login')->latest('occurred_at')->first();

    expect($event)->not->toBeNull()
        ->and($event?->event_category)->toBe('auth')
        ->and(data_get($event?->properties, 'method'))->toBe('password')
        ->and(data_get($event?->properties, 'client_origin'))->toBe('web')
        ->and(data_get($event?->properties, 'client_transport'))->toBe('web')
        ->and($event?->identity?->external_id)->toBe($user->id);
});

it('stitches login telemetry to browser identity cookies when present', function () {
    SignalsConsentFixture::grant(['analytics', 'identity_linkage']);

    $user = User::factory()->create();

    $this->withCookie('sig_vid', 'sig_anon_browser')
        ->withCookie('sig_sid', 'sig_session_browser')
        ->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])
        ->assertRedirect('/dashboard');

    $event = SignalEvent::query()->where('event_name', 'auth.login')->latest('occurred_at')->first();

    expect($event)->not->toBeNull()
        ->and($event?->identity?->anonymous_id)->toBe('sig_anon_browser')
        ->and($event?->session?->session_identifier)->toBe('sig_session_browser');
});

it('does not break password login when signals ingestion fails', function () {
    SignalsConsentFixture::grant(['analytics', 'identity_linkage']);

    $this->mock(SignalIngestion::class, function (MockInterface $mock): void {
        $mock->shouldReceive('handle')->andThrow(new RuntimeException('Signals ingestion failed.'));
    });

    $user = User::factory()->create();

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($user);
    expect(SignalEvent::query()->where('event_name', 'auth.login')->exists())->toBeFalse();
});

it('records a signals event when a report is submitted', function () {
    SignalsConsentFixture::grant(['analytics', 'identity_linkage']);

    $user = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $this->actingAs($user)
        ->postJson('/api/v1/reports', [
            'entity_type' => 'event',
            'entity_id' => $event->id,
            'category' => 'wrong_info',
        ])
        ->assertCreated();

    $signalEvent = SignalEvent::query()->where('event_name', 'report.submitted')->latest('occurred_at')->first();

    expect($signalEvent)->not->toBeNull()
        ->and(data_get($signalEvent?->properties, 'entity_type'))->toBe('event')
        ->and(data_get($signalEvent?->properties, 'entity_id'))->toBe($event->id);
});

it('records a signals event when signup completes', function () {
    SignalsConsentFixture::grant(['analytics', 'identity_linkage']);

    $user = app(CreateNewUser::class)->create([
        'name' => 'Signals Signup',
        'email' => 'signals-signup@example.com',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ]);

    $signalEvent = SignalEvent::query()->where('event_name', 'auth.signup.completed')->latest('occurred_at')->first();

    expect($user->email)->toBe('signals-signup@example.com')
        ->and($signalEvent)->not->toBeNull()
        ->and($signalEvent?->identity?->external_id)->toBe($user->id)
        ->and(data_get($signalEvent?->properties, 'has_email'))->toBeTrue();
});

it('records a signals event when a password reset completes', function () {
    SignalsConsentFixture::grant(['analytics', 'identity_linkage']);

    $user = User::factory()->create();

    app(ResetUserPassword::class)->reset($user, [
        'password' => 'ResetPassword123!',
        'password_confirmation' => 'ResetPassword123!',
    ]);

    $signalEvent = SignalEvent::query()->where('event_name', 'auth.password_reset.completed')->latest('occurred_at')->first();

    expect($signalEvent)->not->toBeNull()
        ->and($signalEvent?->identity?->external_id)->toBe($user->id)
        ->and(Hash::check('ResetPassword123!', (string) $user->password))->toBeTrue();
});

it('records a signals event when email verification completes', function () {
    SignalsConsentFixture::grant(['analytics', 'identity_linkage']);

    $user = User::factory()->create();

    event(new Verified($user));

    $signalEvent = SignalEvent::query()->where('event_name', 'auth.email_verified')->latest('occurred_at')->first();

    expect($signalEvent)->not->toBeNull()
        ->and($signalEvent?->identity?->external_id)->toBe($user->id);
});

it('does not break report submission when signals ingestion fails', function () {
    SignalsConsentFixture::grant(['analytics', 'identity_linkage']);

    $this->mock(SignalIngestion::class, function (MockInterface $mock): void {
        $mock->shouldReceive('handle')->andThrow(new RuntimeException('Signals ingestion failed.'));
    });

    $user = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $this->actingAs($user)
        ->postJson('/api/v1/reports', [
            'entity_type' => 'event',
            'entity_id' => $event->id,
            'category' => 'wrong_info',
        ])
        ->assertCreated();

    expect(SignalEvent::query()->where('event_name', 'report.submitted')->exists())->toBeFalse();
});

it('records a signals event when a notification is read via the api', function () {
    SignalsConsentFixture::grant(['analytics', 'identity_linkage']);

    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $message = createTestRecord(NotificationInbox::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->getKey(),
        'family' => NotificationFamily::EventUpdate->value,
        'trigger' => NotificationTrigger::EventCancelled->value,
        'priority' => NotificationPriority::Normal->value,
        'title' => 'Cancelled event',
        'body' => 'Cancelled body',
        'data' => [
            'channels_attempted' => ['in_app'],
            'meta' => ['inbox_visible' => true],
            'action_url' => null,
            'entity_type' => null,
            'entity_id' => null,
        ],
        'read_at' => null,
    ]);

    $this->postJson("/api/v1/notifications/{$message->id}/read")
        ->assertOk();

    $this->postJson("/api/v1/notifications/{$message->id}/read")
        ->assertOk();

    $signalEvent = SignalEvent::query()->where('event_name', 'notification.read')->latest('occurred_at')->first();

    expect($signalEvent)->not->toBeNull()
        ->and(data_get($signalEvent?->properties, 'notification_id'))->toBe($message->id)
        ->and(SignalEvent::query()->where('event_name', 'notification.read')->count())->toBe(1);
});

it('does not break notification reads when signals ingestion fails', function () {
    SignalsConsentFixture::grant(['analytics', 'identity_linkage']);

    $this->mock(SignalIngestion::class, function (MockInterface $mock): void {
        $mock->shouldReceive('handle')->andThrow(new RuntimeException('Signals ingestion failed.'));
    });

    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $message = createTestRecord(NotificationInbox::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->getKey(),
        'family' => NotificationFamily::EventUpdate->value,
        'trigger' => NotificationTrigger::EventCancelled->value,
        'priority' => NotificationPriority::Normal->value,
        'title' => 'Cancelled event',
        'body' => 'Cancelled body',
        'data' => [
            'channels_attempted' => ['in_app'],
            'meta' => ['inbox_visible' => true],
            'action_url' => null,
            'entity_type' => null,
            'entity_id' => null,
        ],
        'read_at' => null,
    ]);

    $this->postJson("/api/v1/notifications/{$message->id}/read")
        ->assertOk();

    expect($message->fresh()?->read_at)->not->toBeNull()
        ->and(SignalEvent::query()->where('event_name', 'notification.read')->exists())->toBeFalse();
});

it('records a signals event when all notifications are marked as read from the inbox page', function () {
    SignalsConsentFixture::grant(['analytics', 'identity_linkage']);

    $user = User::factory()->create();

    createTestRecord(NotificationInbox::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->getKey(),
        'family' => NotificationFamily::EventUpdate->value,
        'priority' => NotificationPriority::Normal->value,
        'trigger' => NotificationTrigger::EventUpdated->value,
        'title' => 'Unread only',
        'body' => 'Unread body',
        'data' => [
            'channels_attempted' => ['in_app'],
            'meta' => ['inbox_visible' => true],
            'action_url' => null,
            'entity_type' => null,
            'entity_id' => null,
        ],
        'read_at' => null,
    ]);

    createTestRecord(NotificationInbox::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->getKey(),
        'family' => NotificationFamily::EventUpdate->value,
        'priority' => NotificationPriority::Normal->value,
        'trigger' => NotificationTrigger::EventUpdated->value,
        'title' => 'Unread only 2',
        'body' => 'Unread body',
        'data' => [
            'channels_attempted' => ['in_app'],
            'meta' => ['inbox_visible' => true],
            'action_url' => null,
            'entity_type' => null,
            'entity_id' => null,
        ],
        'read_at' => null,
    ]);

    Livewire::actingAs($user)
        ->test(NotificationsIndex::class)
        ->call('markAllAsRead')
        ->assertHasNoErrors();

    $signalEvent = SignalEvent::query()->where('event_name', 'notification.read_all')->latest('occurred_at')->first();

    expect($signalEvent)->not->toBeNull()
        ->and(data_get($signalEvent?->properties, 'updated_count'))->toBe(2);
});

it('records signals events for api and saved search executions', function () {
    SignalsConsentFixture::grant(['analytics', 'identity_linkage']);

    $user = User::factory()->create();
    $event = Event::factory()->create([
        'title' => 'Signals Search Event',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);
    $savedSearch = SavedSearchFactory::new()->create([
        'user_id' => $user->id,
        'query' => 'Signals',
        'filters' => ['language_codes' => ['ms']],
    ]);

    $this->getJson('/api/v1/events?filter[search]=Signals')
        ->assertOk();

    Sanctum::actingAs($user);

    $this->postJson("/api/v1/saved-searches/{$savedSearch->id}/execute")
        ->assertOk();

    $searchEvents = SignalEvent::query()
        ->where('event_name', 'search.executed')
        ->orderBy('occurred_at')
        ->get();
    $surfaces = $searchEvents
        ->map(fn (SignalEvent $signalEvent): mixed => data_get($signalEvent->properties, 'surface'))
        ->filter(fn (mixed $surface): bool => is_string($surface) && $surface !== '')
        ->values()
        ->all();

    expect($searchEvents)->toHaveCount(2)
        ->and($surfaces)->toContain('api.events.index', 'saved_search.execute')
        ->and($event->title)->toBe('Signals Search Event');
});

it('records one normalized saved-search execution signal including zero-value location', function () {
    SignalsConsentFixture::grant(['analytics', 'identity_linkage']);

    $user = User::factory()->create();
    $savedSearch = SavedSearchFactory::new()->create([
        'user_id' => $user->id,
        'query' => 'Signals Zero Location',
        'filters' => [
            'language_codes' => [' ms ', ''],
            'not_a_filter' => 'ignored',
        ],
        'lat' => 0.0,
        'lng' => 0.0,
        'radius_km' => null,
    ]);

    Sanctum::actingAs($user);

    $this->postJson("/api/v1/saved-searches/{$savedSearch->id}/execute")
        ->assertOk();

    $signals = SignalEvent::query()
        ->where('event_name', 'search.executed')
        ->get();

    expect($signals)->toHaveCount(1);

    $signal = $signals->sole();

    expect(data_get($signal->properties, 'surface'))->toBe('saved_search.execute')
        ->and(data_get($signal->properties, 'query'))->toBe('Signals Zero Location')
        ->and(data_get($signal->properties, 'saved_search_id'))->toBe($savedSearch->id)
        ->and(data_get($signal->properties, 'result_count'))->toBe(0)
        ->and(data_get($signal->properties, 'filters.language_codes'))->toBe(['ms'])
        ->and(data_get($signal->properties, 'filters'))->not->toHaveKey('not_a_filter')
        ->and(data_get($signal->properties, 'filters.lat'))->toBe(0)
        ->and(data_get($signal->properties, 'filters.lng'))->toBe(0)
        ->and(data_get($signal->properties, 'filter_keys'))->toContain('lat', 'lng', 'language_codes')
        ->and($signal->identity?->external_id)->toBe($user->id);
});

it('records normalized client context for api and mobile search telemetry', function () {
    SignalsConsentFixture::grant(['analytics', 'identity_linkage']);

    Event::factory()->create([
        'title' => 'Signals Client Context Event',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $this->getJson('/api/v1/events?filter[search]=Default%20API')
        ->assertOk();

    $this->getJson('/api/v1/events?filter[search]=Mobile%20Android&origin=android')
        ->assertOk();

    $this->withHeaders([
        'X-Ilmu360-Client-Origin' => 'iosapp',
        'X-Ilmu360-Client-Name' => 'ilmu360 iOS',
        'X-Ilmu360-Client-Version' => '1.2.3',
        'X-Ilmu360-Client-Build' => '456',
    ])->getJson('/api/v1/events?filter[search]=Mobile%20iOS')
        ->assertOk();

    $signalEvents = SignalEvent::query()
        ->where('event_name', 'search.executed')
        ->get();

    $defaultApiEvent = $signalEvents->first(
        fn (SignalEvent $signalEvent): bool => data_get($signalEvent->properties, 'query') === 'Default API',
    );
    $iosEvent = $signalEvents->first(
        fn (SignalEvent $signalEvent): bool => data_get($signalEvent->properties, 'query') === 'Mobile iOS',
    );
    $androidEvent = $signalEvents->first(
        fn (SignalEvent $signalEvent): bool => data_get($signalEvent->properties, 'query') === 'Mobile Android',
    );

    expect($defaultApiEvent)->not->toBeNull()
        ->and(data_get($defaultApiEvent?->properties, 'surface'))->toBe('api.events.index')
        ->and(data_get($defaultApiEvent?->properties, 'client_origin'))->toBe('api')
        ->and(data_get($defaultApiEvent?->properties, 'client_family'))->toBe('api')
        ->and(data_get($defaultApiEvent?->properties, 'client_transport'))->toBe('api')
        ->and($iosEvent)->not->toBeNull()
        ->and(data_get($iosEvent?->properties, 'client_origin'))->toBe('ios')
        ->and(data_get($iosEvent?->properties, 'client_origin_source'))->toBe('header:X-Ilmu360-Client-Origin')
        ->and(data_get($iosEvent?->properties, 'client_platform'))->toBe('ios')
        ->and(data_get($iosEvent?->properties, 'client_family'))->toBe('mobile')
        ->and(data_get($iosEvent?->properties, 'client_transport'))->toBe('api')
        ->and(data_get($iosEvent?->properties, 'client_name'))->toBe('ilmu360 iOS')
        ->and(data_get($iosEvent?->properties, 'client_version'))->toBe('1.2.3')
        ->and(data_get($iosEvent?->properties, 'client_build'))->toBe('456')
        ->and($androidEvent)->not->toBeNull()
        ->and(data_get($androidEvent?->properties, 'client_origin'))->toBe('android')
        ->and(data_get($androidEvent?->properties, 'client_origin_source'))->toBe('query:origin')
        ->and(data_get($androidEvent?->properties, 'client_platform'))->toBe('android')
        ->and(data_get($androidEvent?->properties, 'client_family'))->toBe('mobile')
        ->and(data_get($androidEvent?->properties, 'client_transport'))->toBe('api');
});

it('records listing filtered events for filter-only discovery traffic', function () {
    SignalsConsentFixture::grant(['analytics', 'identity_linkage']);

    Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $this->getJson('/api/v1/events?filter[status]=approved')
        ->assertOk();

    $signalEvent = SignalEvent::query()->where('event_name', 'listing.filtered')->latest('occurred_at')->first();

    expect($signalEvent)->not->toBeNull()
        ->and($signalEvent?->event_category)->toBe('discovery')
        ->and(data_get($signalEvent?->properties, 'interaction_type'))->toBe('filter');
});

it('does not break search execution when signals ingestion fails', function () {
    SignalsConsentFixture::grant(['analytics', 'identity_linkage']);

    $this->mock(SignalIngestion::class, function (MockInterface $mock): void {
        $mock->shouldReceive('handle')->andThrow(new RuntimeException('Signals ingestion failed.'));
    });

    $user = User::factory()->create();
    $savedSearch = SavedSearchFactory::new()->create([
        'user_id' => $user->id,
        'query' => 'Signals',
        'filters' => ['language_codes' => ['ms']],
    ]);

    $this->getJson('/api/v1/events?filter[search]=Signals')
        ->assertOk();

    Sanctum::actingAs($user);

    $this->postJson("/api/v1/saved-searches/{$savedSearch->id}/execute")
        ->assertOk();

    expect(SignalEvent::query()->where('event_name', 'search.executed')->exists())->toBeFalse();
});

it('keeps password login functional without granting analytics consent', function () {
    $user = User::factory()->create();

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($user);
    expect(SignalEvent::query()->where('event_name', 'auth.login')->exists())->toBeFalse();
});

it('records analytics-only login without an external identity or application session identifier', function () {
    SignalsConsentFixture::grant();
    $user = User::factory()->create();

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect('/dashboard');

    $event = SignalEvent::query()->where('event_name', 'auth.login')->sole();

    expect($event->identity?->external_id)->toBeNull()
        ->and($event->signal_session_id)->toBeNull();
});
