<?php

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateCredential;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use AIArmada\Events\Contracts\RegistrationServiceInterface;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Data\EventVisibility;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources\AffiliateLinkResource\Pages\EditAffiliateLink;
use App\Features\Engagement\Actions\ManageEngagementAccountLifecycleAction;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\EntryPoints\Livewire\Pages\SubmitEvent\Create;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Events\Models\Series;
use App\Features\Identity\EntryPoints\Fortify\CreateNewUser;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\References\Models\Reference;
use App\Features\Registration\Models\EventCheckin;
use App\Features\Registration\Models\Registration;
use App\Features\SavedSearches\EntryPoints\Livewire\Pages\SavedSearchesIndex;
use App\Features\ShareTracking\Actions\MemberProfiles\EnsureMemberAffiliateProfileAction;
use App\Features\ShareTracking\Api\BrowserSelectionWriter;
use App\Features\ShareTracking\Api\Data\ShareSubject;
use App\Features\ShareTracking\Api\Enums\ShareSubjectType;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeType;
use App\Features\ShareTracking\EntryPoints\Livewire\Pages\DakwahIndex;
use App\Features\ShareTracking\Models\ShareSourceAttributionReceipt;
use App\Features\ShareTracking\Persistence\CommittedVisitLookup;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Services\ShareTrackingAnalyticsService;
use App\Models\User;
use App\Shared\ShareTracking\ShareRequestContext;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

beforeEach(function (): void {
    $this->seed(EventRoleSeeder::class);

    $this->sharer = User::factory()->create();

    config(['share-tracking.reporting.reporting_start' => '2026-10-01']);
});

function shareTrackingToken(TestCase $testCase, User $sharer, string $url, ?string $title = null): string
{
    $payload = $testCase
        ->actingAs($sharer)
        ->getJson(route('share.payload', [
            'url' => $url,
            'text' => 'Share this page',
            'title' => $title ?? 'Shared Page',
        ]))
        ->assertOk()
        ->json();

    expect(data_get($payload, 'tracking_token'))->toBeString()->not->toBe('');

    return (string) data_get($payload, 'tracking_token');
}

function shareLandingCookie(TestCase $testCase, User $sharer, string $url, ?string $title = null): string
{
    $payload = $testCase
        ->actingAs($sharer)
        ->getJson(route('share.payload', [
            'url' => $url,
            'text' => 'Share this page',
            'title' => $title ?? 'Shared Page',
        ]))
        ->assertOk()
        ->json();

    // WP3 cutover: the emitted share URL is a branded short redirect, so
    // the harness traverses the mandated 302 hop (same as
    // wp1LandingCookie). Every assertion below still reads the
    // destination landing exactly as before.
    $landingResponse = $testCase->followingRedirects()->get($payload['url']);
    $cookie = $landingResponse->getCookie(config('share-tracking.cookie.name'));

    auth()->logout();

    expect($cookie)->not->toBeNull();

    return (string) $cookie?->getValue();
}

function shareExtractSharedUrlFromWhatsAppRedirect(TestResponse $response): string
{
    $location = (string) $response->headers->get('Location');

    expect($location)->not->toBeEmpty();

    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    $payload = (string) ($query['text'] ?? '');

    preg_match('/https?:\/\/\S+/', $payload, $matches);

    expect($matches[0] ?? null)->not->toBeNull();

    return $matches[0] ?? '';
}

/**
 * @return array{domain_tag: EventTerm, discipline_tag: EventTerm, institution: Institution, person: Person}
 */
function shareSubmitEventFixtures(): array
{
    return [
        'domain_tag' => submitEventTerm('domain'),
        'discipline_tag' => submitEventTerm('discipline'),
        'institution' => Institution::factory()->create(['status' => 'verified']),
        'person' => Person::factory()->create(['status' => 'verified']),
    ];
}

/**
 * @param  array{domain_tag: EventTerm, discipline_tag: EventTerm, institution: Institution, person: Person}  $fixtures
 * @return array<string, mixed>
 */
function shareSubmitEventFormData(array $fixtures, array $overrides = []): array
{
    return array_merge([
        'title' => 'Attributed Submitted Event',
        'submission_country_id' => (string) ensureTestMalaysiaCountry()->getKey(),
        'domain_tags' => [$fixtures['domain_tag']->id],
        'discipline_tags' => [$fixtures['discipline_tag']->id],
        'event_category_ids' => eventCategoryId('kuliah_ceramah'),
        'event_date' => now()->addDays(5)->toDateString(),
        'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
        'description' => 'Attributed event submission description',
        'event_format' => EventFormat::InPerson->value,
        'visibility' => EventVisibility::Public->value,
        'gender' => EventGenderRestriction::All->value,
        'age_group' => [EventAgeGroup::AllAges->value],
        'languages' => [languageId('ms')],
        'primary_organizer_id' => $fixtures['institution']->id,
        'persons' => [$fixtures['person']->id],
        'submitter_name' => 'Guest Submitter',
        'submitter_email' => 'guest-submitter@example.com',
    ], $overrides);
}

test('multi-level commission payouts stay off while members can create share links', function () {
    expect(config('affiliates.payouts.multi_level.enabled'))->toBeFalse()
        ->and(config('affiliates.upline.enabled'))->toBeFalse()
        ->and(config('affiliates.payouts.currency'))->toBe('MYR')
        ->and(config('affiliates.payouts.minimum_amount'))->toBe(5000)
        ->and(config('affiliates.payouts.maturity_days'))->toBe(30);

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $this->actingAs($this->sharer)
        ->get(route('events.show', $event))
        ->assertOk();

    expect(AffiliateLink::count())->toBe(0);

    $response = $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
        ]));

    $response->assertOk();

    // WP3 cutover: the emitted share URL is a branded short redirect;
    // the share token crosses the mandated 302 hop, never the payload.
    $sharedUrl = (string) $response->json('url');

    expect($sharedUrl)->toStartWith(url('/k/'));

    $hopTarget = (string) $this->get($sharedUrl)->assertRedirect()->headers->get('Location');

    expect($hopTarget)->toContain('share=')
        ->and(AffiliateLink::count())->toBe(1);

    $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
        ]))
        ->assertOk();

    expect(AffiliateLink::count())->toBe(1);
});

test('a deactivated share link records no later visits or attributed signup credit', function () {
    $destination = route('events.index');
    $cookie = shareLandingCookie($this, $this->sharer, $destination, 'Events');
    $link = AffiliateLink::query()
        ->whereIn('affiliate_id', Affiliate::query()->select('id')
            ->where('owner_type', $this->sharer->getMorphClass())
            ->where('owner_id', $this->sharer->getKey()))
        ->firstOrFail();
    $analytics = app(ShareTrackingAnalyticsService::class);
    $summaryBefore = $analytics->summaryForAccount($this->sharer);
    $visitsBefore = AffiliateTouchpoint::query()
        ->where('affiliate_link_id', $link->getKey())
        ->where('touchpoint_type', 'visit')
        ->count();
    $shortLink = $link->trackedLink()->firstOrFail();

    $link->update(['deactivated_at' => now()]);

    $shortRedirect = $this->get(url('/k/'.$shortLink->slug))->assertRedirect();
    $redirectTarget = (string) $shortRedirect->headers->get('Location');
    parse_str((string) parse_url($redirectTarget, PHP_URL_QUERY), $redirectQuery);

    expect($redirectQuery)->not->toHaveKey('share');

    $this->withCredentials()
        ->withCookie(config('share-tracking.cookie.name'), $cookie)
        ->get($destination)
        ->assertOk();

    $visitor = User::factory()->create();
    $signupRequest = Request::create($destination, 'POST');
    $signupRequest->cookies->set((string) config('share-tracking.cookie.name'), $cookie);
    $signupKey = ShareOutcomeBusinessKey::signup((string) $visitor->getKey());
    app(AffiliatesShareTrackingService::class)->recordSignup($visitor, ShareRequestContext::fromRequest($signupRequest));

    $receipt = ShareSourceAttributionReceipt::query()
        ->where('business_key', $signupKey)
        ->firstOrFail();
    $summaryAfter = $analytics->summaryForAccount($this->sharer);

    expect($receipt->isAttributed())->toBeFalse()
        ->and(AffiliateConversion::query()->where('idempotency_key', hash('sha256', $signupKey))->exists())->toBeFalse()
        ->and(AffiliateTouchpoint::query()
            ->where('affiliate_link_id', $link->getKey())
            ->where('touchpoint_type', 'visit')
            ->count())->toBe($visitsBefore)
        ->and($summaryAfter['visits'])->toBe($summaryBefore['visits']);
});

test('a paused member share profile falls back to an untracked platform link', function () {
    $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.index'),
            'text' => 'Share this page',
            'title' => 'Events',
        ]))
        ->assertOk();

    $affiliate = Affiliate::query()
        ->where('owner_type', $this->sharer->getMorphClass())
        ->where('owner_id', $this->sharer->getKey())
        ->firstOrFail();
    $affiliate->forceFill(['paused_at' => now()])->save();
    $trackedLinkCount = AffiliateLink::query()->count();

    $response = $this->actingAs($this->sharer)
        ->getJson(route('share.redirect', [
            'provider' => 'whatsapp',
            'url' => route('events.index'),
            'text' => 'Share this page',
        ]))
        ->assertRedirect();

    $target = (string) $response->headers->get('Location');

    expect($target)->toStartWith('https://wa.me/')
        ->and($target)->not->toContain('/k/')
        ->and(AffiliateLink::query()->count())->toBe($trackedLinkCount);

    $payload = $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.index'),
            'text' => 'Share this page',
            'title' => 'Events',
        ]))
        ->assertOk()
        ->json();

    expect($payload['url'])->toBe(route('events.index'))
        ->and($payload)->not->toHaveKey('tracking_token')
        ->and(AffiliateLink::query()->count())->toBe($trackedLinkCount);
});

test('disabled share profile fallback still validates public destinations', function () {
    $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.index'),
            'text' => 'Share this page',
            'title' => 'Events',
        ]))
        ->assertOk();

    $affiliate = Affiliate::query()
        ->where('owner_type', $this->sharer->getMorphClass())
        ->where('owner_id', $this->sharer->getKey())
        ->firstOrFail();
    $affiliate->forceFill(['paused_at' => now()])->save();

    $this->actingAs($this->sharer)
        ->getJson(route('share.redirect', [
            'provider' => 'whatsapp',
            'url' => 'javascript:alert(1)',
            'text' => 'Share this page',
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('url');
});

test('deleting share tracking detaches links-managed rows only for that sharer', function (): void {
    $service = app(AffiliatesShareTrackingService::class);
    $deletedData = $service->createOrReuseLink($this->sharer, route('events.index'));
    $otherUser = User::factory()->create();
    $keptData = $service->createOrReuseLink($otherUser, route('events.index'));

    $deletedLink = AffiliateLink::query()->findOrFail($deletedData->id);
    $keptLink = AffiliateLink::query()->findOrFail($keptData->id);
    $tracked = $deletedLink->trackedLink()->firstOrFail();
    $keptTracked = $keptLink->trackedLink()->firstOrFail();
    $click = $tracked->clicks()->create([
        'occurred_at' => now(),
        'ip_address' => '203.0.113.1',
    ]);

    $service->deleteUserTracking($this->sharer);

    $this->assertDatabaseMissing($deletedLink->getTable(), ['id' => $deletedLink->id]);

    // WP3 cutover (accepted Wp3ShortLinkTest contract): the deleted
    // sharer's managed row survives as a scrubbed minimal public
    // redirect with its subject repointed at the nil UUID, so the
    // short URL keeps opening with zero credit and no private identity.
    // Its clicks survive on the detached row, unlinked from the user.
    $this->assertDatabaseHas($tracked->getTable(), [
        'id' => $tracked->id,
        'name' => 'Detached link redirect',
        'subject_type' => $deletedLink->getMorphClass(),
        'subject_id' => null,
    ]);
    $this->assertDatabaseHas($click->getTable(), ['id' => $click->id]);
    $this->assertDatabaseHas($keptLink->getTable(), ['id' => $keptLink->id]);
    $this->assertDatabaseHas($keptTracked->getTable(), [
        'id' => $keptTracked->id,
        'subject_id' => $keptLink->id,
    ]);
});

test('explicit copy-link and native-share actions record outbound share touchpoints for authenticated users', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $trackingToken = shareTrackingToken($this, $this->sharer, route('events.show', $event), $event->title);

    $this->actingAs($this->sharer)
        ->postJson(route('share.track'), [
            'provider' => 'copy_link',
            'tracking_token' => $trackingToken,
        ])
        ->assertNoContent();

    $this->actingAs($this->sharer)
        ->postJson(route('share.track'), [
            'provider' => 'native_share',
            'tracking_token' => $trackingToken,
        ])
        ->assertNoContent();

    expect(Affiliate::count())->toBe(1)
        ->and(AffiliateLink::count())->toBe(1)
        ->and(AffiliateAttribution::query()->where('attribution_type', 'outbound_share')->count())->toBe(1)
        ->and(AffiliateLink::query()->firstOrFail()->clicks)->toBe(0)
        ->and(AffiliateLink::query()->firstOrFail()->trackedLink()->firstOrFail()->human_clicks)->toBe(0)
        ->and(AffiliateTouchpoint::query()->where('touchpoint_type', 'outbound_share')->count())->toBe(2);

    $providers = AffiliateTouchpoint::query()
        ->where('touchpoint_type', 'outbound_share')
        ->get()
        ->map(fn (AffiliateTouchpoint $touchpoint): ?string => $touchpoint->channel)
        ->filter()
        ->values()
        ->all();

    expect($providers)->toContain('copy_link', 'native_share');
});

test('share payload includes a tracking token for authenticated and anonymous sharers', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $authenticatedPayload = $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
        ]))
        ->assertOk()
        ->json();

    auth()->logout();

    $guestPayload = $this->getJson(route('share.payload', [
        'url' => route('events.show', $event),
        'text' => 'Share this event',
        'title' => $event->title,
    ]))
        ->assertOk()
        ->json();

    // WP3 cutover: the emitted URLs are branded short redirects; the
    // share token and origin cross the mandated 302 hop.
    $authenticatedHop = (string) $this->get((string) data_get($authenticatedPayload, 'url'))->assertRedirect()->headers->get('Location');

    parse_str((string) parse_url($authenticatedHop, PHP_URL_QUERY), $shareQuery);
    $shareToken = (string) ($shareQuery['share'] ?? '');

    expect(preg_match('/^[a-z0-9]{16}$/', $shareToken))->toBe(1)
        ->and($shareToken)->toBe((string) data_get($authenticatedPayload, 'tracking_token'))
        ->and($authenticatedHop)->not->toContain('origin=web');

    $guestHop = (string) $this->get((string) data_get($guestPayload, 'url'))->assertRedirect()->headers->get('Location');

    expect(data_get($authenticatedPayload, 'tracking_token'))->toBeString()->not->toBe('')
        ->and(data_get($guestPayload, 'tracking_token'))->toBeString()->not->toBe('')
        ->and($guestHop)->toContain((string) data_get($guestPayload, 'tracking_token'))
        ->and($guestHop)->not->toContain('origin=web')
        ->and(data_get($authenticatedPayload, 'guest_credential'))->toBeNull()
        ->and(data_get($guestPayload, 'guest_credential'))->toBeString()->not->toBe('');
});

test('share payload resolves reference slugs without UUID casting errors', function () {
    $reference = Reference::factory()->create([
        'slug' => 'al-bayan-fatwa-syeikh-ali-jumah',
        'status' => 'verified',
    ]);

    $referencePayload = $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('references.show', $reference),
            'text' => 'Share this reference',
            'title' => $reference->title,
        ]))
        ->assertOk()
        ->assertJsonPath('tracking_token', fn (mixed $token): bool => is_string($token) && $token !== '')
        ->json();

    // WP3 cutover: branded short redirect; the share token crosses the hop.
    $referenceUrl = (string) data_get($referencePayload, 'url');

    expect($referenceUrl)->toStartWith(url('/k/'));

    $referenceHop = (string) $this->get($referenceUrl)->assertRedirect()->headers->get('Location');

    expect($referenceHop)->toContain('share=');
});

test('share redirect resolves non uuid reference slugs without server errors', function () {
    $reference = Reference::factory()->create([
        'slug' => 'fiqh-muamalat',
        'status' => 'verified',
        'published_at' => now()->subDay(),
    ]);

    $redirectResponse = $this->actingAs($this->sharer)
        ->get(route('share.redirect', [
            'provider' => 'whatsapp',
            'url' => route('references.show', $reference),
            'text' => 'Share this reference',
            'title' => $reference->title,
        ]));

    $redirectResponse->assertRedirect();

    $sharedUrl = shareExtractSharedUrlFromWhatsAppRedirect($redirectResponse);

    $this->followingRedirects()->get($sharedUrl)->assertOk();

    $link = AffiliateLink::query()->firstOrFail();

    expect($link->subject_type)->toBe('reference')
        ->and($link->subject_key)->toBe('reference:'.$reference->id)
        ->and($link->destination_url)->toBe(route('references.show', $reference));
});

test('api share payload exposes origin-aware mobile and native share data', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $iosPayload = $this->actingAs($this->sharer)
        ->getJson(route('api.client.share.payload', [
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
            'origin' => 'iosapp',
        ]))
        ->assertOk()
        ->json();

    $repeatedIosPayload = $this->actingAs($this->sharer)
        ->getJson(route('api.client.share.payload', [
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
            'origin' => 'iosapp',
        ]))
        ->assertOk()
        ->json();

    $androidPayload = $this->actingAs($this->sharer)
        ->getJson(route('api.client.share.payload', [
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
            'origin' => 'android',
        ]))
        ->assertOk()
        ->json();

    $ipadOsPayload = $this->actingAs($this->sharer)
        ->getJson(route('api.client.share.payload', [
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
            'origin' => 'ipadOs',
        ]))
        ->assertOk()
        ->json();

    parse_str((string) parse_url((string) data_get($iosPayload, 'channel_urls.copy_link'), PHP_URL_QUERY), $copyLinkQuery);
    parse_str((string) parse_url((string) data_get($iosPayload, 'channel_urls.native_share'), PHP_URL_QUERY), $nativeShareQuery);

    // WP3 cutover: origin crosses the short-redirect hop, not the payload.
    $iosHop = (string) $this->get((string) data_get($iosPayload, 'url'))->assertRedirect()->headers->get('Location');
    $copyLinkHop = (string) $this->get((string) data_get($iosPayload, 'channel_urls.copy_link'))->assertRedirect()->headers->get('Location');
    $ipadHop = (string) $this->get((string) data_get($ipadOsPayload, 'url'))->assertRedirect()->headers->get('Location');

    expect(data_get($iosPayload, 'origin'))->toBe('iosapp')
        ->and(data_get($iosPayload, 'supported_channels'))->toContain('copy_link', 'native_share', 'whatsapp')
        ->and(data_get($iosPayload, 'supported_origins'))->toContain('web', 'iosapp', 'android', 'macapp')
        ->and($iosHop)->toContain('origin=iosapp')
        ->and($copyLinkHop)->toContain('origin=iosapp')
        ->and(data_get($copyLinkQuery, config('share-tracking.provider_query_parameter', 'channel')))->toBe('copy_link')
        ->and(data_get($nativeShareQuery, config('share-tracking.provider_query_parameter', 'channel')))->toBe('native_share')
        ->and(data_get($iosPayload, 'native_share.url'))->toBe(data_get($iosPayload, 'channel_urls.native_share'))
        ->and((string) data_get($iosPayload, 'native_share.message'))->toContain((string) data_get($iosPayload, 'channel_urls.native_share'))
        ->and((string) data_get($iosPayload, 'tracking_token'))->toBe((string) data_get($repeatedIosPayload, 'tracking_token'))
        ->and((string) data_get($iosPayload, 'tracking_token'))->not->toBe((string) data_get($androidPayload, 'tracking_token'))
        ->and(data_get($ipadOsPayload, 'origin'))->toBe('ipados')
        ->and($ipadHop)->toContain('origin=ipados');
});

test('share origin is stored on links outbound shares and landing attributions', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $payload = $this->actingAs($this->sharer)
        ->getJson(route('api.client.share.payload', [
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
            'origin' => 'android',
        ]))
        ->assertOk()
        ->json();

    $trackingToken = (string) data_get($payload, 'tracking_token');
    $link = AffiliateLink::query()->where('custom_slug', $trackingToken)->firstOrFail();

    expect($link->origin)->toBe('android');

    Sanctum::actingAs($this->sharer);

    $this->postJson(route('api.client.share.track'), [
        'provider' => 'native_share',
        'tracking_token' => $trackingToken,
    ])->assertNoContent();

    $outboundTouchpoint = AffiliateTouchpoint::query()
        ->where('touchpoint_type', 'outbound_share')
        ->latest('touched_at')
        ->firstOrFail();

    expect($outboundTouchpoint->origin)->toBe('android');

    $this->followingRedirects()->get((string) data_get($payload, 'channel_urls.copy_link'))->assertOk();

    $attribution = AffiliateAttribution::query()->latest('first_seen_at')->firstOrFail();
    $visit = AffiliateTouchpoint::query()
        ->where('touchpoint_type', 'visit')
        ->latest('touched_at')
        ->firstOrFail();

    expect($attribution->origin)->toBe('android')
        ->and($visit->origin)->toBe('android');
});

test('landing attributions preserve copy and native share channels', function (string $provider) {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $payload = $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
        ]))
        ->assertOk()
        ->json();

    // The emitted share URL is a branded redirect without its own query
    // string; recipient-side parameters join with the correct separator.
    $landingUrl = $payload['url'].(str_contains($payload['url'], '?') ? '&' : '?').http_build_query([
        (string) config('share-tracking.provider_query_parameter', 'channel') => $provider,
    ]);

    $this->followingRedirects()->get($landingUrl)->assertOk();

    $attribution = AffiliateAttribution::query()->latest('first_seen_at')->firstOrFail();
    $visit = AffiliateTouchpoint::query()
        ->where('touchpoint_type', 'visit')
        ->latest('touched_at')
        ->firstOrFail();

    expect($attribution->channel)->toBe($provider)
        ->and($visit->channel)->toBe($provider)
        ->and($attribution->landing_url)->not->toContain('origin=web')
        ->and($attribution->landing_url)->toContain(route('events.show', $event));
})->with([
    'copy link' => 'copy_link',
    'native share' => 'native_share',
]);

test('share tracking rejects invalid tokens', function () {
    $this->postJson(route('share.track'), [
        'provider' => 'copy_link',
        'tracking_token' => 'invalid-token',
    ])->assertUnprocessable();

    $this->actingAs($this->sharer)
        ->postJson(route('share.track'), [
            'provider' => 'copy_link',
            'tracking_token' => 'invalid-token',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('tracking_token');

    expect(AffiliateTouchpoint::query()->where('touchpoint_type', 'outbound_share')->count())->toBe(0);
});

test('share redirects record outbound shares for guest callers', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $response = $this->get(route('share.redirect', [
        'provider' => 'whatsapp',
        'url' => route('events.show', $event),
        'text' => 'Share this event',
        'title' => $event->title,
    ]));

    $response->assertRedirect();

    $location = (string) $response->headers->get('Location');

    // WP3 cutover: the provider intent carries the short URL; the share
    // token crosses the short-redirect hop.
    $sharedUrl = shareExtractSharedUrlFromWhatsAppRedirect($response);
    $hopTarget = (string) $this->get($sharedUrl)->assertRedirect()->headers->get('Location');

    expect($location)->toContain('whatsapp')
        ->and($hopTarget)->toContain((string) config('share-tracking.query_parameter', 'share'))
        ->and(AffiliateTouchpoint::query()->where('touchpoint_type', 'outbound_share')->count())->toBe(1);
});

test('share tracking records outbound shares for guest callers', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $payload = $this->getJson(route('share.payload', [
        'url' => route('events.show', $event),
        'text' => 'Share this event',
        'title' => $event->title,
    ]))
        ->assertOk()
        ->json();

    $trackingToken = (string) data_get($payload, 'tracking_token');
    $guestCredential = (string) data_get($payload, 'guest_credential');

    expect($guestCredential)->toBeString()->not->toBeEmpty();

    $this->withHeader((string) config('share-tracking.guest_credential.header', 'X-Guest-Credential'), $guestCredential)
        ->postJson(route('share.track'), [
            'provider' => 'copy_link',
            'tracking_token' => $trackingToken,
        ])
        ->assertNoContent();

    expect(AffiliateTouchpoint::query()->where('touchpoint_type', 'outbound_share')->count())->toBe(1);
});

test('threads redirect records an outbound share touchpoint for authenticated users', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $response = $this->actingAs($this->sharer)
        ->get(route('share.redirect', [
            'provider' => 'threads',
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
        ]));

    $response->assertRedirect();

    expect(Affiliate::count())->toBe(1)
        ->and(AffiliateLink::count())->toBe(1)
        ->and(AffiliateTouchpoint::query()->where('touchpoint_type', 'outbound_share')->count())->toBe(1);

    $touchpoint = AffiliateTouchpoint::query()
        ->where('touchpoint_type', 'outbound_share')
        ->first();

    expect($touchpoint)->not->toBeNull()
        ->and($touchpoint?->channel)->toBe('threads');
});

test('equivalent filtered search urls reuse the same canonical share link', function () {
    $firstUrl = config('app.url').'/majlis?search=fiqh&person_ids%5B0%5D=b&person_ids%5B1%5D=a';
    $secondUrl = config('app.url').'/majlis?person_ids%5B0%5D=a&person_ids%5B1%5D=b&search=fiqh';

    $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => $firstUrl,
            'text' => 'Explore these results',
            'title' => 'Search Results',
        ]))
        ->assertOk();

    $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => $secondUrl,
            'text' => 'Explore these results',
            'title' => 'Search Results',
        ]))
        ->assertOk();

    expect(AffiliateLink::count())->toBe(1);

    $link = AffiliateLink::query()->first();

    expect($link)->not->toBeNull()
        ->and($link?->subject_type)->toBe('search')
        ->and($link?->subject_key)->toContain('search:');
});

test('opening a shared link creates an attribution and landing visit', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $payload = $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
        ]))
        ->assertOk()
        ->json();

    $response = $this->followingRedirects()->get($payload['url']);

    $response->assertOk();
    expect($response->getCookie(config('share-tracking.cookie.name')))->not->toBeNull()
        ->and(AffiliateAttribution::count())->toBe(1)
        ->and(AffiliateTouchpoint::query()->where('touchpoint_type', 'visit')->count())->toBe(1);

    $visit = AffiliateTouchpoint::query()->where('touchpoint_type', 'visit')->first();

    expect($visit)->not->toBeNull()
        ->and($visit?->metadata['visit_kind'] ?? null)->toBe('landing')
        ->and($visit?->subject_type)->toBe('event');
});

test('new signups are attributed after a shared landing', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $payload = $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
        ]))
        ->assertOk()
        ->json();

    $landingResponse = $this->followingRedirects()->get($payload['url']);
    $cookie = $landingResponse->getCookie(config('share-tracking.cookie.name'));

    expect($cookie)->not->toBeNull();

    $request = Request::create('/register', 'POST');
    $request->cookies->set(config('share-tracking.cookie.name'), $cookie?->getValue());
    app()->instance('request', $request);

    // Canonical subject fields only: the frozen visitor_key must keep
    // matching the landing cookie, or the accepted browser-winner check
    // (selection + visitor_key + landing type) honestly refuses credit.
    AffiliateAttribution::query()->latest('first_seen_at')->firstOrFail()->forceFill([
        'subject_type' => 'event',
        'subject_key' => 'event:canonical-signup-subject',
        'subject_title_snapshot' => $event->title,
        'subject_id' => $event->id,
        'affiliate_link_id' => AffiliateLink::query()->value('id'),
        'attribution_type' => 'landing',
        'channel' => 'direct',
        'sharer_user_id' => $this->sharer->id,
    ])->save();

    $newUser = app(CreateNewUser::class)->create([
        'name' => 'Shared Signup User',
        'email' => 'shared-signup@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    expect($newUser)->toBeInstanceOf(User::class);

    $this->assertDatabaseHas('affiliate_conversions', [
        'conversion_type' => 'signup',
        'subject_title_snapshot' => $event->title,
        'external_reference' => 'share-outcome:signup:user:'.$newUser->id,
        'actor_user_id' => $newUser->id,
        'sharer_user_id' => $this->sharer->id,
        'subject_type' => 'event',
        'subject_id' => $event->id,
        'subject_key' => 'event:canonical-signup-subject',
    ]);
});

test('event registrations are attributed after a shared landing', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $event->accessPolicy()?->delete();

    $event->accessPolicy()->create([
        'registration_required' => true,
        'capacity' => 50,
        'opens_at' => now()->subDay(),
        'closes_at' => now()->addDay(),
    ]);

    $payload = $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
        ]))
        ->assertOk()
        ->json();

    $landingResponse = $this->followingRedirects()->get($payload['url']);

    $landingResponse->assertOk();

    $cookie = $landingResponse->getCookie(config('share-tracking.cookie.name'));

    expect($cookie)->not->toBeNull();

    // The registrant is a guest: drop the sharer session so this request
    // is not misattributed as authenticated self-referral credit.
    auth()->forgetGuards();

    $response = $this
        ->withCredentials()
        ->withCookie(config('share-tracking.cookie.name'), $cookie?->getValue())
        ->postJson(route('api.events.registrations.store', $event), [
            'name' => 'Guest Registrant',
            'email' => 'guest-registrant@example.com',
        ]);

    $response->assertCreated();

    $registration = Registration::query()
        ->where('event_id', $event->id)
        ->forPrimaryContact('guest-registrant@example.com')
        ->first();

    expect($registration)->not->toBeNull()
        ->and($registration?->resolvedEmail())->toBe('guest-registrant@example.com')
        ->and($registration?->statusValue())->toBe('confirmed');

    $this->assertDatabaseHas('affiliate_conversions', [
        'conversion_type' => 'event_registration',
        'sharer_user_id' => $this->sharer->id,
        'subject_id' => $event->id,
    ]);
});

test('event saves and going actions are attributed through authenticated api actions', function (string $routeName, string $outcomeType, string $method) {
    $visitor = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDay(),
    ]);

    $payload = $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
        ]))
        ->assertOk()
        ->json();

    $landingResponse = $this->followingRedirects()->get($payload['url']);
    $cookie = $landingResponse->getCookie(config('share-tracking.cookie.name'));

    expect($cookie)->not->toBeNull();

    Sanctum::actingAs($visitor);

    $response = $this->withCredentials()
        ->withCookie(config('share-tracking.cookie.name'), $cookie?->getValue());

    if ($method === 'put') {
        $response
            ->putJson(route($routeName, $event))
            ->assertCreated();
    } else {
        $response
            ->postJson(route($routeName, $event))
            ->assertCreated();
    }

    $this->assertDatabaseHas('affiliate_conversions', [
        'conversion_type' => $outcomeType,
        'sharer_user_id' => $this->sharer->id,
        'actor_user_id' => $visitor->id,
        'subject_id' => $event->id,
    ]);
})->with([
    'event save' => ['api.events.saved.update', 'event_save', 'put'],
    'event going' => ['api.events.going.update', 'event_going', 'put'],
]);

test('saved-search creation is attributed after a shared search landing', function () {
    $visitor = User::factory()->create();
    $searchUrl = config('app.url').'/majlis?search=fiqh';

    $payload = $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => $searchUrl,
            'text' => 'Explore these results',
            'title' => 'Search Results',
        ]))
        ->assertOk()
        ->json();

    $landingResponse = $this->followingRedirects()->get($payload['url']);
    $cookie = $landingResponse->getCookie(config('share-tracking.cookie.name'));

    expect($cookie)->not->toBeNull();

    Livewire::withCookie(config('share-tracking.cookie.name'), $cookie?->getValue())
        ->actingAs($visitor)
        ->test(SavedSearchesIndex::class)
        ->set('name', 'Fiqh Alerts')
        ->set('query', 'fiqh')
        ->set('notify', 'daily')
        ->call('save')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('affiliate_conversions', [
        'conversion_type' => 'saved_search_created',
        'sharer_user_id' => $this->sharer->id,
        'actor_user_id' => $visitor->id,
        'subject_type' => 'search',
    ]);
});

test('event check-ins are attributed after a shared landing', function () {
    $visitor = User::factory()->create();
    $startsAt = now('Asia/Kuala_Lumpur')->addHour()->utc();

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => $startsAt,
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);

    $event->accessPolicy()?->delete();

    $cookie = shareLandingCookie($this, $this->sharer, route('events.show', $event), $event->title);

    Livewire::withCookie(config('share-tracking.cookie.name'), $cookie)
        ->actingAs($visitor)
        ->test('pages.events.show', ['event' => $event])
        ->call('checkIn')
        ->assertSet('isCheckedIn', true);

    $checkin = EventCheckin::query()
        ->where('event_id', $event->id)
        ->where('attendee_id', $visitor->id)
        ->latest('checked_in_at')
        ->firstOrFail();

    $this->assertDatabaseHas('affiliate_conversions', [
        'conversion_type' => 'event_checkin',
        'external_reference' => 'share-outcome:event_checkin:checkin:'.$checkin->id,
        'sharer_user_id' => $this->sharer->id,
        'actor_user_id' => $visitor->id,
        'subject_id' => $event->id,
    ]);
});

test('registration refunds reverse attributed registration and check-in outcomes', function () {
    $visitor = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);
    $registration = Registration::factory()->create([
        'event_id' => $event->id,
        'registrant_type' => $visitor->getMorphClass(),
        'registrant_id' => $visitor->getKey(),
        'status' => 'confirmed',
    ]);
    $checkin = EventCheckin::factory()->create([
        'event_id' => $event->id,
        'event_registration_id' => $registration->getKey(),
        'attendee_type' => $visitor->getMorphClass(),
        'attendee_id' => $visitor->getKey(),
        'check_in_source' => 'organizer_verified',
    ]);
    $cookie = shareLandingCookie($this, $this->sharer, route('events.show', $event), $event->title);
    $request = Request::create('/', 'GET', [], [config('share-tracking.cookie.name') => $cookie]);
    $trackingService = app(AffiliatesShareTrackingService::class);

    $registrationKey = ShareOutcomeBusinessKey::eventRegistration((string) $registration->getKey());
    $checkinKey = ShareOutcomeBusinessKey::eventCheckin((string) $checkin->getKey());

    $trackingService->recordOutcome(
        ShareOutcomeType::EventRegistration,
        $registrationKey,
        ShareSubject::for(ShareSubjectType::Event->value, (string) $event->getKey(), (string) $event->title),
        $visitor,
        ShareRequestContext::fromRequest($request),
    );
    $trackingService->recordOutcome(
        ShareOutcomeType::EventCheckin,
        $checkinKey,
        ShareSubject::for(ShareSubjectType::Event->value, (string) $event->getKey(), (string) $event->title),
        $visitor,
        ShareRequestContext::fromRequest($request),
    );

    $registrationConversion = AffiliateConversion::query()
        ->where('idempotency_key', hash('sha256', $registrationKey))
        ->firstOrFail();
    $checkinConversion = AffiliateConversion::query()
        ->where('idempotency_key', hash('sha256', $checkinKey))
        ->firstOrFail();

    expect($registrationConversion->sharer_user_id)->toBe($this->sharer->getKey())
        ->and($checkinConversion->sharer_user_id)->toBe($this->sharer->getKey());

    app(RegistrationServiceInterface::class)->refund((string) $registration->getKey(), 'Customer refund');

    expect($registrationConversion->fresh()->status)->toBeInstanceOf(ReversedConversion::class)
        ->and($checkinConversion->fresh()->status)->toBeInstanceOf(ReversedConversion::class);
});

test('event submissions are attributed after a shared landing', function () {
    fakePrayerTimesApi();

    $fixtures = shareSubmitEventFixtures();
    $cookie = shareLandingCookie($this, $this->sharer, route('submit-event.create'), 'Submit Event');
    $title = 'Attributed Guest Submission '.uniqid();

    setSubmitEventFormState(
        Livewire::withCookie(config('share-tracking.cookie.name'), $cookie)
            ->test(Create::class),
        shareSubmitEventFormData($fixtures, [
            'title' => $title,
            'submitter_email' => 'submitted-'.uniqid().'@example.com',
        ]),
    )
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('submit-event.success'));

    $occurrence = EventOccurrence::query()->where('title', $title)->firstOrFail();
    $event = Event::query()->whereKey($occurrence->event_id)->firstOrFail();
    $submission = EventSubmission::query()->where('event_occurrence_id', $occurrence->id)->firstOrFail();

    $this->assertDatabaseHas('affiliate_conversions', [
        'conversion_type' => 'event_submission',
        'external_reference' => 'share-outcome:event_submission:submission:'.$submission->id,
        'sharer_user_id' => $this->sharer->id,
        'subject_id' => $event->id,
    ]);
});

test('follow actions are attributed across supported public followable pages', function (string $component, string $routeName, string $parameter, callable $recordFactory, string $outcomeType, string $subjectKey) {
    $visitor = User::factory()->create();
    $record = $recordFactory();

    $cookie = shareLandingCookie($this, $this->sharer, route($routeName, $record), data_get($record, 'title', data_get($record, 'name', 'Shared Page')));

    Livewire::withCookie(config('share-tracking.cookie.name'), $cookie)
        ->actingAs($visitor)
        ->test($component, [$parameter => $record])
        ->assertSet('isFollowing', false)
        ->call('toggleFollow')
        ->assertSet('isFollowing', true);

    $conversion = AffiliateConversion::query()
        ->where('conversion_type', $outcomeType)
        ->where('actor_user_id', $visitor->id)
        ->where('subject_id', $record->id)
        ->firstOrFail();

    expect($conversion->sharer_user_id)->toBe((string) $this->sharer->id)
        ->and($conversion->external_reference)->toStartWith('share-outcome:'.$outcomeType.':follow:');
})->with(fn (): array => [
    'institution follow' => ['pages.institutions.show', 'institutions.show', 'institution', fn () => Institution::factory()->create([
        'status' => 'verified',
    ]), 'institution_follow', 'institution'],
    'person follow' => ['pages.persons.show', 'persons.show', 'person', fn () => Person::factory()->create([
        'status' => 'verified',
    ]), 'person_follow', 'person'],
    'series follow' => ['pages.series.show', 'series.show', 'series', fn () => Series::factory()->create([
        'visibility' => 'public',
    ]), 'series_follow', 'series'],
    'reference follow' => ['pages.references.show', 'references.show', 'reference', fn () => Reference::factory()->create([
        'status' => 'verified',
    ]), 'reference_follow', 'reference'],
]);

test('guest follow actions redirect to login with the current page as intended destination', function (string $component, string $routeName, string $parameter, callable $recordFactory) {
    $record = $recordFactory();

    Livewire::test($component, [$parameter => $record])
        ->call('toggleFollow')
        ->assertRedirect(route('login', ['redirect' => route($routeName, $record, absolute: false)]));
})->with(fn (): array => [
    'institution guest follow redirect' => ['pages.institutions.show', 'institutions.show', 'institution', fn () => Institution::factory()->create([
        'status' => 'verified',
    ])],
    'person guest follow redirect' => ['pages.persons.show', 'persons.show', 'person', fn () => Person::factory()->create([
        'status' => 'verified',
    ])],
    'series guest follow redirect' => ['pages.series.show', 'series.show', 'series', fn () => Series::factory()->create([
        'visibility' => 'public',
    ])],
    'reference guest follow redirect' => ['pages.references.show', 'references.show', 'reference', fn () => Reference::factory()->create([
        'status' => 'verified',
    ])],
]);

test('impact dashboard highlights event check-ins and submissions', function () {
    fakePrayerTimesApi();

    $visitor = User::factory()->create();
    $startsAt = now('Asia/Kuala_Lumpur')->addHour()->utc();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => $startsAt,
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);

    $event->accessPolicy()?->delete();

    $eventCookie = shareLandingCookie($this, $this->sharer, route('events.show', $event), $event->title);

    Livewire::withCookie(config('share-tracking.cookie.name'), $eventCookie)
        ->actingAs($visitor)
        ->test('pages.events.show', ['event' => $event])
        ->call('checkIn')
        ->assertSet('isCheckedIn', true);

    $submissionFixtures = shareSubmitEventFixtures();
    $submissionCookie = shareLandingCookie($this, $this->sharer, route('submit-event.create'), 'Submit Event');
    $submissionTitle = 'Dashboard Submission '.uniqid();

    setSubmitEventFormState(
        Livewire::withCookie(config('share-tracking.cookie.name'), $submissionCookie)
            ->test(Create::class),
        shareSubmitEventFormData($submissionFixtures, [
            'title' => $submissionTitle,
            'submitter_email' => 'dashboard-submission-'.uniqid().'@example.com',
        ]),
    )
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('submit-event.success'));

    $eventLink = AffiliateLink::query()
        ->whereIn('affiliate_id', Affiliate::query()->select('id')
            ->where('owner_type', $this->sharer->getMorphClass())
            ->where('owner_id', $this->sharer->getKey()))
        ->where('destination_url', route('events.show', $event))
        ->firstOrFail();

    $submissionLink = AffiliateLink::query()
        ->whereIn('affiliate_id', Affiliate::query()->select('id')
            ->where('owner_type', $this->sharer->getMorphClass())
            ->where('owner_id', $this->sharer->getKey()))
        ->where('destination_url', route('submit-event.create'))
        ->firstOrFail();

    $previousLocale = app()->getLocale();
    app()->setLocale('en');

    try {
        $this->actingAs($this->sharer)
            ->get(route('dakwah'))
            ->assertOk()
            ->assertSee('Recorded Check-ins')
            ->assertSee(__('Event Submissions'));

        $this->actingAs($this->sharer)
            ->get(route('dakwah.links.show', ['link' => $eventLink->id]))
            ->assertOk()
            ->assertSee('Recorded Check-ins');

        $this->actingAs($this->sharer)
            ->get(route('dakwah.links.show', ['link' => $submissionLink->id]))
            ->assertOk()
            ->assertSee(__('Event Submissions'));
    } finally {
        app()->setLocale($previousLocale);
    }
});

test('impact dashboard top subjects use canonical affiliate subject fields', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);

    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
        ]))
        ->assertOk();

    $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('persons.show', $person),
            'text' => 'Share this person',
            'title' => $person->formatted_name,
        ]))
        ->assertOk();

    $eventLink = AffiliateLink::query()->where('destination_url', route('events.show', $event))->firstOrFail();
    $personLink = AffiliateLink::query()->where('destination_url', route('persons.show', $person))->firstOrFail();
    $affiliate = Affiliate::query()->findOrFail($eventLink->affiliate_id);

    $eventAttribution = AffiliateAttribution::query()->forceCreate([
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subject_type' => 'event',
        'subject_key' => $eventLink->subject_key,
        'subject_instance' => 'share_tracking_link',
        'subject_title_snapshot' => $event->title,
        'cookie_value' => 'event-top-subject-cookie',
        'landing_url' => $eventLink->destination_url,
        'affiliate_link_id' => $eventLink->id,
        'attribution_type' => 'landing',
        'sharer_user_id' => $this->sharer->id,
        'first_seen_at' => now()->subHour(),
        'last_seen_at' => now()->subHour(),
    ]);

    AffiliateTouchpoint::query()->forceCreate([
        'affiliate_attribution_id' => $eventAttribution->id,
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subject_type' => 'event',
        'subject_key' => $eventLink->subject_key,
        'subject_instance' => 'share_tracking_link',
        'subject_title_snapshot' => $event->title,
        'affiliate_link_id' => $eventLink->id,
        'visitor_key' => 'event-top-subject-visitor',
        'touchpoint_type' => 'visit',
        'metadata' => ['visit_kind' => 'landing'],
        'url' => $eventLink->destination_url,
        'touched_at' => now()->subMinutes(50),
    ]);

    AffiliateTouchpoint::query()->forceCreate([
        'affiliate_attribution_id' => $eventAttribution->id,
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subject_type' => 'event',
        'subject_key' => $eventLink->subject_key,
        'subject_instance' => 'share_tracking_link',
        'subject_title_snapshot' => $event->title,
        'affiliate_link_id' => $eventLink->id,
        'visitor_key' => 'event-top-subject-visitor-2',
        'touchpoint_type' => 'visit',
        'metadata' => ['visit_kind' => 'landing'],
        'url' => $eventLink->destination_url,
        'touched_at' => now()->subMinutes(45),
    ]);

    AffiliateConversion::query()->forceCreate([
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'affiliate_attribution_id' => $eventAttribution->id,
        'subject_type' => 'event',
        'subject_key' => $eventLink->subject_key,
        'subject_instance' => 'share_tracking_link',
        'subject_title_snapshot' => $event->title,
        'conversion_type' => 'event_registration',
        'external_reference' => 'event_registration:top-subject:1',
        'value_minor' => 0,
        'subtotal_minor' => 0,
        'commission_minor' => 0,
        'commission_currency' => 'MYR',
        'status' => ApprovedConversion::class,
        'affiliate_link_id' => $eventLink->id,
        'sharer_user_id' => $this->sharer->id,
        'subject_id' => $event->id,
        'occurred_at' => now()->subMinutes(40),
    ]);

    $personAttribution = AffiliateAttribution::query()->forceCreate([
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subject_type' => 'person',
        'subject_key' => $personLink->subject_key,
        'subject_instance' => 'share_tracking_link',
        'subject_title_snapshot' => $person->formatted_name,
        'cookie_value' => 'person-top-subject-cookie',
        'landing_url' => $personLink->destination_url,
        'affiliate_link_id' => $personLink->id,
        'attribution_type' => 'landing',
        'first_seen_at' => now()->subMinutes(30),
        'last_seen_at' => now()->subMinutes(30),
    ]);

    AffiliateTouchpoint::query()->forceCreate([
        'affiliate_attribution_id' => $personAttribution->id,
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subject_type' => 'person',
        'subject_key' => $personLink->subject_key,
        'subject_instance' => 'share_tracking_link',
        'subject_title_snapshot' => $person->formatted_name,
        'affiliate_link_id' => $personLink->id,
        'visitor_key' => 'person-top-subject-visitor',
        'touchpoint_type' => 'visit',
        'url' => $personLink->destination_url,
        'touched_at' => now()->subMinutes(25),
    ]);

    $eventLinkData = app(ShareTrackingAnalyticsService::class)->findLinkForUser($this->sharer, $eventLink->id);

    expect($eventLinkData)->not->toBeNull();

    $recentVisits = app(ShareTrackingAnalyticsService::class)->recentVisitsForLink($this->sharer, $eventLinkData);
    $recentResponses = app(ShareTrackingAnalyticsService::class)->recentOutcomesForUser($this->sharer);

    expect($recentVisits->first())->not->toBeNull()
        ->and($recentVisits->first()?->subjectType)->toBe('event')
        ->and($recentVisits->first()?->subjectKey)->toBe($eventLink->subject_key)
        ->and($recentResponses->first())->not->toBeNull()
        ->and($recentResponses->first()?->subjectType)->toBe('event')
        ->and($recentResponses->first()?->subjectId)->toBe((string) $event->id)
        ->and($recentResponses->first()?->subjectKey)->toBe($eventLink->subject_key);

    $component = Livewire::actingAs($this->sharer)
        ->test(DakwahIndex::class);

    /** @var DakwahIndex $instance */
    $instance = $component->instance();

    expect($instance->topSubjects->first())->toMatchArray([
        'subject_type' => 'event',
        'subject_key' => $eventLink->subject_key,
        'title_snapshot' => $event->title,
        'links' => 1,
        'visits' => 2,
        'event_registrations' => 1,
        'total_outcomes' => 1,
    ]);

    $this->actingAs($this->sharer)
        ->get(route('dakwah'))
        ->assertOk()
        ->assertSee('Top Shared Subjects')
        ->assertSee($event->title);

    $this->actingAs($this->sharer)
        ->get(route('dakwah.links.show', ['link' => $eventLink->id]))
        ->assertOk()
        ->assertDontSee($eventLink->subject_key);
});

test('resolved active attribution prefers canonical affiliate subject fields', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);

    $cookie = shareLandingCookie($this, $this->sharer, route('events.show', $event), $event->title);

    $attribution = AffiliateAttribution::query()
        ->where('attribution_type', 'landing')
        ->latest('first_seen_at')
        ->firstOrFail();

    $attribution->forceFill([
        'subject_type' => 'event',
        'subject_key' => 'event:canonical-subject',
        'subject_title_snapshot' => $event->title,
        'subject_id' => $event->id,
    ])->save();

    $request = Request::create(route('events.show', $event));
    $request->cookies->set((string) config('share-tracking.cookie.name'), $cookie);

    $resolved = app(AffiliatesShareTrackingService::class)->resolveActiveAttribution(ShareRequestContext::fromRequest($request));

    expect($resolved)->not->toBeNull()
        ->and($resolved?->subjectType)->toBe('event')
        ->and($resolved?->subjectId)->toBe((string) $event->id)
        ->and($resolved?->subjectKey)->toBe('event:canonical-subject')
        ->and($resolved?->titleSnapshot)->toBe($event->title);
});

test('impact dashboard exposes provider channel performance', function () {
    $visitor = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);

    $redirectResponse = $this->actingAs($this->sharer)
        ->get(route('share.redirect', [
            'provider' => 'whatsapp',
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
        ]))
        ->assertRedirect();

    $sharedUrl = shareExtractSharedUrlFromWhatsAppRedirect($redirectResponse);

    $landingResponse = $this->followingRedirects()->get($sharedUrl);
    $cookie = $landingResponse->getCookie(config('share-tracking.cookie.name'));

    expect($cookie)->not->toBeNull();

    Sanctum::actingAs($visitor);

    $this->withCredentials()
        ->withCookie(config('share-tracking.cookie.name'), $cookie?->getValue())
        ->putJson(route('api.events.saved.update', $event))
        ->assertCreated();

    $attribution = AffiliateAttribution::query()->latest('created_at')->firstOrFail();
    $link = AffiliateLink::query()
        ->whereIn('affiliate_id', Affiliate::query()->select('id')
            ->where('owner_type', $this->sharer->getMorphClass())
            ->where('owner_id', $this->sharer->getKey()))
        ->firstOrFail();

    expect(AffiliateTouchpoint::query()->where('channel', 'whatsapp')->exists())->toBeTrue();

    $providerBreakdown = app(ShareTrackingAnalyticsService::class)
        ->providerBreakdownForUser($this->sharer);

    expect($providerBreakdown)->toHaveCount(1)
        ->and($providerBreakdown->first()['provider'])->toBe('whatsapp')
        ->and($providerBreakdown->first()['outbound_shares'])->toBe(1)
        ->and($providerBreakdown->first()['visits'])->toBe(1)
        ->and($providerBreakdown->first()['distinct_browsers'])->toBe(1)
        ->and($providerBreakdown->first()['outcomes'])->toBe(1);

    $this->actingAs($this->sharer)
        ->get(route('dakwah'))
        ->assertOk()
        ->assertSee(__('Sharing channels'));

    $this->actingAs($this->sharer)
        ->get(route('dakwah.links.show', ['link' => $link->id]))
        ->assertOk()
        ->assertSee('Share Channels');
});

test('provider visitor counts read native channel fields', function () {
    $payload = $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.index', ['search' => 'telegram-provider-fallback']),
            'text' => 'Telegram provider',
            'title' => 'Telegram provider',
        ]))
        ->assertOk()
        ->json();

    $link = AffiliateLink::query()
        ->where('destination_url', route('events.index', ['search' => 'telegram-provider-fallback']))
        ->firstOrFail();

    $affiliate = Affiliate::query()->findOrFail($link->affiliate_id);

    $attribution = AffiliateAttribution::query()->forceCreate([
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subject_key' => $link->id,
        'subject_instance' => 'share_tracking_link',
        'cookie_value' => 'provider-fallback-cookie',
        'landing_url' => $payload['url'],
        'attribution_type' => 'landing',
        'affiliate_link_id' => $link->id,
        'visitor_key' => 'visitor-fallback-key',
        'first_seen_at' => now()->subMinute(),
        'last_seen_at' => now()->subMinute(),
    ]);

    AffiliateTouchpoint::query()->forceCreate([
        'affiliate_attribution_id' => $attribution->id,
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'affiliate_link_id' => $link->id,
        'touchpoint_type' => 'visit',
        'visitor_key' => 'visitor-fallback-key',
        'channel' => 'telegram',
        'url' => route('events.index', ['search' => 'telegram-provider-fallback']),
        'subject_type' => 'search',
        'subject_key' => 'search:telegram-provider-fallback',
        'touched_at' => now(),
    ]);

    $providerBreakdown = app(ShareTrackingAnalyticsService::class)
        ->providerBreakdownForUser($this->sharer);

    expect($providerBreakdown)->toHaveCount(2)
        ->and($providerBreakdown->firstWhere('provider', 'telegram'))->toMatchArray(['visits' => 1, 'distinct_browsers' => 1])
        ->and($providerBreakdown->firstWhere('provider', 'direct'))->toMatchArray(['visits' => 0, 'distinct_browsers' => 1]);
});

test('link outcome breakdown returns integer counts ordered by volume', function () {
    $payload = $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.index', ['search' => 'outcome-breakdown']),
            'text' => 'Outcome Breakdown Link',
            'title' => 'Outcome Breakdown Link',
        ]))
        ->assertOk()
        ->json();

    $link = AffiliateLink::query()
        ->where('destination_url', route('events.index', ['search' => 'outcome-breakdown']))
        ->firstOrFail();

    $affiliate = Affiliate::query()->findOrFail($link->affiliate_id);

    $attribution = AffiliateAttribution::query()->forceCreate([
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subject_key' => $link->id,
        'subject_instance' => 'share_tracking_link',
        'cookie_value' => 'outcome-breakdown-cookie',
        'landing_url' => $payload['url'],
        'affiliate_link_id' => $link->id,
        'attribution_type' => 'landing',
        'first_seen_at' => now()->subMinutes(10),
        'last_seen_at' => now()->subMinutes(10),
    ]);

    AffiliateConversion::query()->forceCreate([
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'affiliate_attribution_id' => $attribution->id,
        'affiliate_link_id' => $link->id,
        'conversion_type' => 'event_checkin',
        'external_reference' => 'event_checkin:outcome-breakdown:1',
        'value_minor' => 0,
        'subtotal_minor' => 0,
        'commission_minor' => 0,
        'commission_currency' => 'MYR',
        'status' => ApprovedConversion::class,
        'occurred_at' => now()->subMinutes(9),
    ]);

    AffiliateConversion::query()->forceCreate([
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'affiliate_attribution_id' => $attribution->id,
        'affiliate_link_id' => $link->id,
        'conversion_type' => 'event_checkin',
        'external_reference' => 'event_checkin:outcome-breakdown:2',
        'value_minor' => 0,
        'subtotal_minor' => 0,
        'commission_minor' => 0,
        'commission_currency' => 'MYR',
        'status' => ApprovedConversion::class,
        'occurred_at' => now()->subMinutes(8),
    ]);

    AffiliateConversion::query()->forceCreate([
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'affiliate_attribution_id' => $attribution->id,
        'affiliate_link_id' => $link->id,
        'conversion_type' => 'event_submission',
        'external_reference' => 'event_submission:outcome-breakdown:1',
        'value_minor' => 0,
        'subtotal_minor' => 0,
        'commission_minor' => 0,
        'commission_currency' => 'MYR',
        'status' => ApprovedConversion::class,
        'occurred_at' => now()->subMinutes(7),
    ]);

    $linkData = app(ShareTrackingAnalyticsService::class)->findLinkForUser($this->sharer, $link->id);

    expect($linkData)->not->toBeNull();

    $breakdown = app(ShareTrackingAnalyticsService::class)->outcomeBreakdownForLink($this->sharer, $linkData);

    expect($breakdown)->toHaveCount(2)
        ->and($breakdown->pluck('outcome_type')->all())->toBe(['event_checkin', 'event_submission'])
        ->and($breakdown->pluck('count')->all())->toBe([2, 1])
        ->and($breakdown->every(fn (array $row): bool => is_int($row['count'])))->toBeTrue();
});

test('impact dashboard can sort by check-ins and filter by response type', function () {
    $checkinPayload = $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.index', ['search' => 'checkin-heavy']),
            'text' => 'Check-in Heavy Link',
            'title' => 'Check-in Heavy Link',
        ]))
        ->assertOk()
        ->json();

    $submissionPayload = $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('submit-event.create'),
            'text' => 'Submission Link',
            'title' => 'Submission Link',
        ]))
        ->assertOk()
        ->json();

    $checkinLink = AffiliateLink::query()->where('destination_url', route('events.index', ['search' => 'checkin-heavy']))->firstOrFail();
    $submissionLink = AffiliateLink::query()->where('destination_url', route('submit-event.create'))->firstOrFail();
    $affiliate = Affiliate::query()->findOrFail($checkinLink->affiliate_id);

    $sharedAttribution = AffiliateAttribution::query()->forceCreate([
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subject_key' => $checkinLink->id,
        'subject_instance' => 'share_tracking_link',
        'cookie_value' => 'checkin-cookie',
        'landing_url' => $checkinLink->destination_url,
        'user_id' => User::factory()->create()->id,
        'affiliate_link_id' => $checkinLink->id,
        'attribution_type' => 'landing',
        'first_seen_at' => now()->subDay(),
        'last_seen_at' => now()->subDay(),
    ]);

    AffiliateConversion::query()->forceCreate([
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'affiliate_attribution_id' => $sharedAttribution->id,
        'affiliate_link_id' => $checkinLink->id,
        'conversion_type' => 'event_checkin',
        'external_reference' => 'event_checkin:seed:1',
        'value_minor' => 0,
        'subtotal_minor' => 0,
        'commission_minor' => 0,
        'commission_currency' => 'MYR',
        'status' => ApprovedConversion::class,
        'occurred_at' => now()->subHours(6),
    ]);

    AffiliateConversion::query()->forceCreate([
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'affiliate_attribution_id' => $sharedAttribution->id,
        'affiliate_link_id' => $checkinLink->id,
        'conversion_type' => 'event_checkin',
        'external_reference' => 'event_checkin:seed:2',
        'value_minor' => 0,
        'subtotal_minor' => 0,
        'commission_minor' => 0,
        'commission_currency' => 'MYR',
        'status' => ApprovedConversion::class,
        'occurred_at' => now()->subHours(5),
    ]);

    $submissionAttribution = AffiliateAttribution::query()->forceCreate([
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subject_key' => $submissionLink->id,
        'subject_instance' => 'share_tracking_link',
        'cookie_value' => 'submission-cookie',
        'landing_url' => $submissionLink->destination_url,
        'affiliate_link_id' => $submissionLink->id,
        'attribution_type' => 'landing',
        'first_seen_at' => now()->subHours(4),
        'last_seen_at' => now()->subHours(4),
    ]);

    AffiliateConversion::query()->forceCreate([
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'affiliate_attribution_id' => $submissionAttribution->id,
        'affiliate_link_id' => $submissionLink->id,
        'conversion_type' => 'event_submission',
        'external_reference' => 'event_submission:seed:1',
        'value_minor' => 0,
        'subtotal_minor' => 0,
        'commission_minor' => 0,
        'commission_currency' => 'MYR',
        'status' => ApprovedConversion::class,
        'occurred_at' => now()->subHours(3),
    ]);

    $component = Livewire::actingAs($this->sharer)
        ->test(DakwahIndex::class)
        ->set('sort', 'checkins');

    /** @var DakwahIndex $instance */
    $instance = $component->instance();
    $sortedLinkIds = collect($instance->links->items())->pluck('id')->all();

    expect($sortedLinkIds[0] ?? null)->toBe($checkinLink->id);

    $filteredComponent = Livewire::actingAs($this->sharer)
        ->test(DakwahIndex::class)
        ->set('outcomeType', 'event_submission');

    /** @var DakwahIndex $filteredInstance */
    $filteredInstance = $filteredComponent->instance();
    $filteredLinkIds = collect($filteredInstance->links->items())->pluck('id')->all();

    expect($filteredLinkIds)->toBe([$submissionLink->id]);
});

test('tracked share ui renders across supported public surfaces', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);

    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    $series = Series::factory()->create([
        'visibility' => 'public',
    ]);
    $series->events()->attach($event->id, [
        'id' => (string) Str::uuid(),
        'event_id' => $event->id,
        'seriesable_type' => Event::class,
        'seriesable_id' => $event->id,
        'sort_order' => 1,
    ]);

    $reference = Reference::factory()->create([
        'status' => 'verified',
    ]);

    $this->get(route('events.index', ['search' => 'fiqh']))
        ->assertSuccessful()
        ->assertSee('payloadEndpoint', false)
        ->assertSee('shareResults()', false)
        ->assertSee('copyShareLink()', false);

    foreach ([
        route('events.show', $event),
        route('institutions.show', $institution),
        route('persons.show', $person),
        route('references.show', $reference),
    ] as $url) {
        $this->get($url)
            ->assertSuccessful()
            ->assertSee('payloadEndpoint', false)
            ->assertSee("copyLink(false, 'instagram')", false)
            ->assertSee("copyLink(false, 'tiktok')", false)
            ->assertSee('social-media-icons/telegram.svg', false);
    }
});

test('impact dashboard pages are only available to the owning sharer', function () {
    $otherUser = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $this->actingAs($this->sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
        ]))
        ->assertOk();

    $link = AffiliateLink::query()->firstOrFail();

    $this->actingAs($this->sharer)
        ->get(route('dakwah'))
        ->assertOk()
        ->assertSee('My shared links');

    $trackedUrl = app(AffiliatesShareTrackingService::class)->attributedUrl(
        $this->sharer,
        $link->destination_url,
        $link->subject_title_snapshot,
    );

    $this->actingAs($this->sharer)
        ->get(route('dakwah.links.show', ['link' => $link->id]))
        ->assertOk()
        ->assertSee($event->title)
        ->assertSee($trackedUrl, false)
        ->assertSee('Your tracked share link')
        ->assertSee(__('Copy Link'));

    $this->actingAs($otherUser)
        ->get(route('dakwah.links.show', ['link' => $link->id]))
        ->assertNotFound();
});

test('admin can view and deactivate a share affiliate link while a member has no access', function () {
    setPermissionsTeamId(null);
    $this->seed(PermissionSeeder::class);

    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $member = User::factory()->create();
    $linkData = app(AffiliatesShareTrackingService::class)->createOrReuseLink($this->sharer, route('events.index'));
    $link = AffiliateLink::query()->findOrFail($linkData->id);

    $this->actingAs($admin)
        ->get(route('filament.admin.resources.affiliate-links.index'))
        ->assertOk()
        ->assertSee((string) Affiliate::query()->whereKey($link->affiliate_id)->value('code'));

    Livewire::actingAs($admin)
        ->test(EditAffiliateLink::class, ['record' => $link->getRouteKey()])
        ->fillForm(['deactivated_at' => now()->toDateTimeString()])
        ->call('save')
        ->assertHasNoErrors();

    expect($link->fresh()->deactivated_at)->not->toBeNull();

    $this->actingAs($member)
        ->get(route('filament.admin.resources.affiliate-links.index'))
        ->assertForbidden();
});

test('share redirect route records outbound provider clicks without visitor visits', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $response = $this->actingAs($this->sharer)
        ->get(route('share.redirect', [
            'provider' => 'whatsapp',
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
        ]))
        ->assertRedirect();

    $link = AffiliateLink::query()->firstOrFail();

    expect(AffiliateLink::count())->toBe(1)
        ->and(AffiliateTouchpoint::query()->where('touchpoint_type', 'visit')->count())->toBe(0)
        ->and(rawurldecode((string) $response->headers->get('Location')))->toContain('channel=whatsapp');

    $this->assertDatabaseHas('affiliate_touchpoints', [
        'affiliate_id' => $link->affiliate_id,
        'affiliate_link_id' => $link->id,
        'channel' => 'whatsapp',
        'touchpoint_type' => 'outbound_share',
    ]);
});

test('deduplicated passive navigation does not acquire browser selection locks', function (): void {
    $cookie = shareLandingCookie($this, $this->sharer, route('events.index'));
    $request = Request::create(route('institutions.index'), 'GET');
    $request->cookies->set((string) config('share-tracking.cookie.name'), $cookie);
    $request->setRouteResolver(fn () => app('router')->getRoutes()->match($request));
    $context = ShareRequestContext::fromRequest($request);

    $service = app(AffiliatesShareTrackingService::class);
    $first = $service->captureRequest($context);
    $visits = AffiliateTouchpoint::query()->where('touchpoint_type', 'visit')->count();

    expect($first)->not->toBeNull()
        ->and($visits)->toBe(2);

    $browserSelections = Mockery::mock(BrowserSelectionWriter::class);
    $browserSelections->shouldNotReceive('lockExisting');
    $service = app()->make(AffiliatesShareTrackingService::class, ['browserSelections' => $browserSelections]);

    expect($service->captureRequest($context))->toBe($first)
        ->and(AffiliateTouchpoint::query()->where('touchpoint_type', 'visit')->count())->toBe($visits);
});

test('committed visit hints cannot suppress missing or expired database visits', function (): void {
    shareLandingCookie($this, $this->sharer, route('events.index'));
    config()->set('share-tracking.visit_cache_store', 'array');

    $visit = AffiliateTouchpoint::query()->where('touchpoint_type', 'visit')->firstOrFail();
    $browserKey = (string) $visit->visitor_key;
    $linkId = (string) $visit->affiliate_link_id;
    $url = (string) $visit->url;
    $key = 'share:committed-visit:'.hash('sha256', serialize([$browserKey, $linkId, $url]));
    $lookup = app(CommittedVisitLookup::class);

    Cache::store('array')->put($key, 'invalid-uuid', 300);
    expect($lookup->exists($browserKey, $linkId, $url))->toBeTrue();

    Cache::store('array')->put($key, (string) $visit->getKey(), 300);
    expect($lookup->exists($browserKey, $linkId, $url))->toBeTrue();

    $visit->update(['touched_at' => now()->subMinutes(6)]);
    expect($lookup->exists($browserKey, $linkId, $url))->toBeFalse();

    $visit->delete();
    expect($lookup->exists($browserKey, $linkId, $url))->toBeFalse();
});

it('rolls back account tracking cleanup when a link deletion is vetoed', function (): void {
    $service = app(AffiliatesShareTrackingService::class);
    $data = $service->createOrReuseLink($this->sharer, route('events.index'));
    $affiliate = $service->findAffiliateForUser($this->sharer);
    expect($affiliate)->not->toBeNull();
    AffiliateLink::deleting(fn (AffiliateLink $link): bool => false);
    expect(fn () => $service->deleteUserTracking($this->sharer))->toThrow(LogicException::class, 'The affiliate link could not be deleted.')
        ->and(AffiliateLink::query()->where('affiliate_id', $affiliate->getKey())->exists())->toBeTrue();
});

it('does not return a member profile when its creation is vetoed', function (): void {
    Affiliate::saving(static fn (): bool => false);

    expect(fn () => OwnerContext::withOwner($this->sharer, fn () => app(EnsureMemberAffiliateProfileAction::class)->ensureForUser(
        (string) $this->sharer->getKey(),
        $this->sharer->name,
        $this->sharer->email,
    )))->toThrow(RuntimeException::class, 'Affiliate creation was vetoed.')
        ->and(app(AffiliatesShareTrackingService::class)->findAffiliateForUser($this->sharer))->toBeNull();
});

it('rolls back tracking cleanup when credential revocation is vetoed', function (): void {
    $service = app(AffiliatesShareTrackingService::class);
    $service->createOrReuseLink($this->sharer, route('events.index'));
    $affiliate = $service->findAffiliateForUser($this->sharer);
    expect($affiliate)->not->toBeNull();

    $credential = OwnerContext::withOwner($this->sharer, fn () => AffiliateCredential::query()->create([
        'affiliate_id' => $affiliate->getKey(),
        'owner_type' => $this->sharer->getMorphClass(),
        'owner_id' => $this->sharer->getKey(),
        'verifier_hash' => hash('sha256', Str::random(64)),
        'status' => 'active',
    ]));
    AffiliateCredential::updating(static fn (): bool => false);

    expect(fn () => $service->deleteUserTracking($this->sharer))->toThrow(RuntimeException::class, 'Credential revocation was vetoed.');
    $this->assertDatabaseHas($credential->getTable(), ['id' => $credential->getKey(), 'status' => 'active']);
    $this->assertDatabaseHas((new AffiliateLink)->getTable(), ['affiliate_id' => $affiliate->getKey()]);
});

it('rolls back engagement detach when a going response deletion is vetoed', function (): void {
    $event = Event::factory()->create(['status' => 'approved']);
    app(ManageInteractionsAction::class)->bookmark($this->sharer, $event);
    $this->sharer->respond($event, 'going');
    $action = app(ManageEngagementAccountLifecycleAction::class);
    $id = (string) $this->sharer->getKey();
    $before = $action->snapshot($id);

    Response::deleting(static fn (): bool => false);

    expect(fn () => $action->detach($id))->toThrow(RuntimeException::class, 'Interaction deletion failed.')
        ->and($action->snapshot($id))->toBe($before);
});

it('deletes tracking links and attributions across multiple deletion chunks', function (): void {
    $service = app(AffiliatesShareTrackingService::class);
    $service->createOrReuseLink($this->sharer, route('events.index'));
    $affiliate = $service->findAffiliateForUser($this->sharer);
    expect($affiliate)->not->toBeNull();

    OwnerContext::withOwner($this->sharer, function () use ($affiliate): void {
        $links = [];
        $attributions = [];

        foreach (range(1, 1001) as $index) {
            $linkId = (string) Str::uuid();
            $url = route('events.index').'?chunk='.$index;
            $links[] = [
                'id' => $linkId,
                'affiliate_id' => $affiliate->getKey(),
                'destination_url' => $url,
                'tracking_url' => $url,
            ];
            $attributions[] = [
                'id' => (string) Str::uuid(),
                'affiliate_id' => $affiliate->getKey(),
                'affiliate_code' => $affiliate->code,
                'affiliate_link_id' => $linkId,
                'owner_type' => $this->sharer->getMorphClass(),
                'owner_id' => $this->sharer->getKey(),
            ];
        }

        AffiliateLink::query()->insert($links);
        AffiliateAttribution::query()->insert($attributions);
    });

    $service->deleteUserTracking($this->sharer);

    expect(AffiliateLink::query()->where('affiliate_id', $affiliate->getKey())->count())->toBe(0)
        ->and(AffiliateAttribution::query()->withoutOwnerScope()->where('affiliate_id', $affiliate->getKey())->count())->toBe(0);
});
