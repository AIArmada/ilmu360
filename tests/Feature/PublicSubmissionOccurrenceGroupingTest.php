<?php

use AIArmada\Authz\Facades\Authz;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use AIArmada\Events\Contracts\EventApprovalWorkflow;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Data\EventVisibility;
use AIArmada\Events\Data\ScheduleKind;
use AIArmada\Events\Features\Catalog\Models\EventAccessPolicy;
use AIArmada\Events\Features\Catalog\Models\EventAudience;
use AIArmada\Events\Features\Catalog\Models\EventAudienceProfile;
use AIArmada\Events\Features\Catalog\Models\EventInvolvement;
use AIArmada\Events\Features\Catalog\Models\EventLink;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventReference;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use AIArmada\Events\Features\Governance\Models\EventApprovalRequest;
use AIArmada\Events\Features\Governance\Models\EventSubmissionLog;
use AIArmada\Events\Features\Governance\States\EventModerationStatus\Approved as SubmissionApproved;
use AIArmada\Events\Features\Taxonomy\Models\EventClassification;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use App\Features\Events\Actions\Authoring\SyncEventClassificationsAction;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\EventSubmissionInput;
use App\Features\Events\Api\EventSubmissionOrganizerKind;
use App\Features\Events\Api\EventSubmissions;
use App\Features\Events\Api\OccurrenceSubmissionReviews;
use App\Features\Events\Api\PublicScheduleSlug;
use App\Features\Events\EntryPoints\Http\Data\EventPayloadData;
use App\Features\Events\EntryPoints\Http\SubmitEventRequestHandler;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Events\Models\Series;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\References\Models\Reference;
use App\Models\User;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\HasMedia;
use Tests\Support\SignalsConsentFixture;

beforeEach(function (): void {
    fakePrayerTimesApi();
    $this->seed(EventRoleSeeder::class);
    eventCategoryId('kuliah_ceramah');
    $this->domainTag = submitEventTerm('domain');
    $this->disciplineTag = submitEventTerm('discipline');
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function publicOccurrenceGroupingPayload(Institution $institution, array $overrides = []): array
{
    $title = (string) ($overrides['title'] ?? 'Tajuk Sumbangan');

    return array_merge([
        'title' => $title,
        'description' => 'Huraian untuk '.$title,
        'event_date' => now()->addDays(8)->toDateString(),
        'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
        'event_format' => EventFormat::InPerson->value,
        'visibility' => EventVisibility::Public->value,
        'gender' => EventGenderRestriction::WomenOnly->value,
        'age_group' => [EventAgeGroup::Adults->value],
        'children_allowed' => false,
        'is_muslim_only' => true,
        'languages' => [languageId('ms')],
        'domain_tags' => [],
        'discipline_tags' => [],
        'persons' => [],
        'primary_organizer_id' => $institution->getKey(),
        'location_type' => 'institution',
        'location_institution_id' => $institution->getKey(),
        'location_same_as_institution' => true,
        'submission_country_id' => (string) ensureTestMalaysiaCountry()->getKey(),
        'event_url' => 'https://example.com/event',
        'live_url' => 'https://live.example.com/event',
        'submitter_name' => 'Public Contributor',
        'submitter_email' => 'public@example.com',
    ], $overrides);
}

function publicOccurrenceGroupingRequest(): Request
{
    return Request::create('/tambah-majlis', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']);
}

function publicOccurrenceGroupingInstitution(string $name = 'Masjid Shah Alam'): Institution
{
    return Institution::factory()->create([
        'name' => $name,
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);
}

it('creates a date-free institutional parent and preserves every contribution on its own occurrence', function (): void {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $institution = publicOccurrenceGroupingInstitution();
    $speaker = Person::factory()->create(['status' => 'verified', 'allow_public_event_submission' => true]);
    $reference = Reference::factory()->create(['status' => 'verified']);
    $series = Series::factory()->create(['visibility' => 'public']);
    $domainTag = $this->domainTag;
    $disciplineTag = $this->disciplineTag;
    $date = now()->addDays(8)->toDateString();
    $mediaSubject = null;

    $result = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Fiqh of Neighbourhoods',
            'event_date' => $date,
            'persons' => [$speaker->getKey()],
            'references' => [$reference->getKey()],
            'series_ids' => [$series->getKey()],
            'recording_url' => 'https://video.example.com/recording',
            'domain_tags' => [$domainTag->getKey()],
            'discipline_tags' => [$disciplineTag->getKey()],
        ]),
        request: publicOccurrenceGroupingRequest(),
        persistRelationships: function (HasMedia $subject) use (&$mediaSubject): void {
            $mediaSubject = $subject;
            $subject->addMedia(UploadedFile::fake()->image('occurrence-cover.png', 1600, 900))
                ->toMediaCollection('cover', 'public');
        },
    );

    $event = $result['event'];
    $occurrence = $result['occurrence'];
    $submission = $result['submission']->fresh();
    $expression = EventTimeExpression::query()->where('event_occurrence_id', $occurrence->getKey())->sole();

    expect($result['grouped'])->toBeTrue()
        ->and($result['parent_created'])->toBeTrue()
        ->and($event->title)->toContain($institution->name)
        ->and($event->title)->toContain(EventPrayerTime::SelepasMaghrib->getLabel())
        ->and($event->title)->not->toContain('Fiqh of Neighbourhoods')
        ->and($event->description)->toBeNull()
        ->and($event->summary)->toBeNull()
        ->and($event->default_venue_id)->toBeNull()
        ->and($event->event_url)->toBeNull()
        ->and($event->live_url)->toBeNull()
        ->and($event->timeExpressions()->count())->toBe(0)
        ->and($event->locations()->count())->toBe(0)
        ->and($event->audiences()->count())->toBe(0)
        ->and($event->links()->count())->toBe(0)
        ->and($submission->event_occurrence_id)->toBe((string) $occurrence->getKey())
        ->and($submission->event_session_id)->toBeNull()
        ->and($occurrence->title)->toBe('Fiqh of Neighbourhoods')
        ->and($occurrence->metadata['description_localized'])->toMatchArray(['ms' => 'Huraian untuk Fiqh of Neighbourhoods'])
        ->and($expression->anchor_code)->toBe('maghrib')
        ->and($expression->metadata['submission_group']['prayer_slot'])->toBe(EventPrayerTime::SelepasMaghrib->value)
        ->and(EventLocation::query()->where('event_occurrence_id', $occurrence->getKey())->sole()->locationable_id)->toBe((string) $institution->getKey())
        ->and(EventAudience::query()->where('event_occurrence_id', $occurrence->getKey())->where('audience_type', 'gender')->value('value'))->toBe(EventGenderRestriction::WomenOnly->value)
        ->and(EventAudienceProfile::query()->where('event_occurrence_id', $occurrence->getKey())->sole()->is_child_friendly)->toBeFalse()
        ->and($event->series()->pluck('event_series.id')->all())->toBe([$series->getKey()])
        ->and(EventLink::query()->where('event_occurrence_id', $occurrence->getKey())->where('link_type', 'recording')->value('url'))->toBe('https://video.example.com/recording')
        ->and(EventLink::query()->where('event_occurrence_id', $occurrence->getKey())->count())->toBe(3)
        ->and(EventClassification::query()->where('event_occurrence_id', $occurrence->getKey())->whereIn('event_term_id', [$domainTag->getKey(), $disciplineTag->getKey()])->count())->toBe(2)
        ->and($occurrence->languages()->pluck('language_code')->all())->toBe(['ms'])
        ->and(EventInvolvement::query()->where('event_occurrence_id', $occurrence->getKey())->where('involveable_id', $speaker->getKey())->exists())->toBeTrue()
        ->and(EventReference::query()->where('event_occurrence_id', $occurrence->getKey())->where('referenceable_id', $reference->getKey())->exists())->toBeTrue()
        ->and($mediaSubject)->toBeInstanceOf(EventOccurrence::class)
        ->and($occurrence->getMedia('cover'))->toHaveCount(1)
        ->and($event->getMedia('cover'))->toBeEmpty()
        ->and($event->card_image_url)->not->toBe(asset('images/placeholders/event-wide-v1.jpg'))
        ->and($occurrence->timezone)->toBe('Asia/Kuala_Lumpur')
        ->and($occurrence->starts_at->setTimezone('Asia/Kuala_Lumpur')->toDateString())->toBe($date);
});

it('reuses the institution type and prayer slot while keeping old occurrence content unchanged', function (): void {
    $institution = publicOccurrenceGroupingInstitution();
    $firstSpeaker = Person::factory()->create(['status' => 'verified', 'allow_public_event_submission' => true]);
    $secondSpeaker = Person::factory()->create(['status' => 'verified', 'allow_public_event_submission' => true]);
    $firstDate = now()->addDays(8)->toDateString();
    $secondDate = now()->addDays(15)->toDateString();

    $first = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Tajuk Pertama',
            'event_date' => $firstDate,
            'persons' => [$firstSpeaker->getKey()],
        ]),
        request: publicOccurrenceGroupingRequest(),
    );
    $firstOccurrenceId = (string) $first['occurrence']->getKey();

    $second = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Tajuk Kedua yang Berbeza',
            'description' => 'Huraian kedua kekal berasingan.',
            'event_date' => $secondDate,
            'persons' => [$secondSpeaker->getKey()],
            'domain_tags' => [$this->domainTag->getKey()],
        ]),
        request: publicOccurrenceGroupingRequest(),
    );

    $event = $first['event']->fresh();
    $firstOccurrence = EventOccurrence::query()->findOrFail($firstOccurrenceId);
    $secondOccurrence = $second['occurrence']->fresh();

    expect($second['event']->getKey())->toBe($first['event']->getKey())
        ->and($second['parent_created'])->toBeFalse()
        ->and($second['grouped'])->toBeTrue()
        ->and($second['occurrence']->getKey())->not->toBe($firstOccurrenceId)
        ->and($event->occurrences()->count())->toBe(2)
        ->and($event->schedule_kind)->toBe(ScheduleKind::CustomChain)
        ->and($event->title)->not->toContain('Tajuk Pertama')
        ->and($firstOccurrence->title)->toBe('Tajuk Pertama')
        ->and($firstOccurrence->metadata['description_localized']['ms'])->toBe('Huraian untuk Tajuk Pertama')
        ->and($secondOccurrence->title)->toBe('Tajuk Kedua yang Berbeza')
        ->and($secondOccurrence->metadata['description_localized']['ms'])->toBe('Huraian kedua kekal berasingan.')
        ->and(EventInvolvement::query()->where('event_occurrence_id', $firstOccurrenceId)->where('involveable_id', $firstSpeaker->getKey())->exists())->toBeTrue()
        ->and(EventInvolvement::query()->where('event_occurrence_id', $secondOccurrence->getKey())->where('involveable_id', $secondSpeaker->getKey())->exists())->toBeTrue()
        ->and(EventSubmission::query()->where('event_id', $event->getKey())->count())->toBe(2)
        ->and(EventTimeExpression::query()->where('event_id', $event->getKey())->whereNull('event_occurrence_id')->count())->toBe(0);
});

it('assigns unique occurrence slugs when identical contributions share a parent and date', function (): void {
    $institution = publicOccurrenceGroupingInstitution();
    $speaker = Person::factory()->create(['status' => 'verified', 'allow_public_event_submission' => true]);
    $payload = publicOccurrenceGroupingPayload($institution, [
        'title' => 'Identical Topic',
        'event_date' => now()->addDays(8)->toDateString(),
        'persons' => [$speaker->getKey()],
    ]);

    $first = app(SubmitEventRequestHandler::class)->handle(
        state: $payload,
        request: publicOccurrenceGroupingRequest(),
    );
    $second = app(SubmitEventRequestHandler::class)->handle(
        state: $payload,
        request: publicOccurrenceGroupingRequest(),
    );

    $firstSlug = (string) $first['occurrence']->slug;
    $secondSlug = (string) $second['occurrence']->slug;
    $discovery = app(App\Features\Events\Queries\PublicScheduleDetailResolver::class);

    expect($second['event']->getKey())->toBe($first['event']->getKey())
        ->and($second['occurrence']->getKey())->not->toBe($first['occurrence']->getKey())
        ->and($firstSlug)->not->toBe($secondSlug)
        ->and($discovery->occurrence($first['event'], $firstSlug)?->getKey())->toBe($first['occurrence']->getKey())
        ->and($discovery->occurrence($second['event'], $secondSlug)?->getKey())->toBe($second['occurrence']->getKey());
});

it('uses the nearest eligible future occurrence as the parent date without per-event lookups', function (): void {
    $institution = publicOccurrenceGroupingInstitution();
    $firstDate = now()->addDays(8)->toDateString();
    $secondDate = now()->addDays(15)->toDateString();

    $first = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Past Group Date',
            'event_date' => $firstDate,
        ]),
        request: publicOccurrenceGroupingRequest(),
    );
    $second = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Next Group Date',
            'event_date' => $secondDate,
        ]),
        request: publicOccurrenceGroupingRequest(),
    );

    DB::table('event_occurrences')->where('id', $first['occurrence']->getKey())->update([
        'starts_at' => now()->subDay(),
        'status' => 'completed',
    ]);
    $loadedEvent = Event::query()
        ->with(['primaryOccurrence', 'displayOccurrence'])
        ->findOrFail($first['event']->getKey());
    $occurrenceQueries = [];

    DB::listen(function (QueryExecuted $query) use (&$occurrenceQueries): void {
        if (str_contains($query->sql, 'event_occurrences')) {
            $occurrenceQueries[] = $query->sql;
        }
    });

    expect($loadedEvent->displayOccurrence?->getKey())->toBe($second['occurrence']->getKey())
        ->and($loadedEvent->starts_at?->toDateString())->toBe($second['occurrence']->starts_at->toDateString())
        ->and($loadedEvent->ends_at?->toDateString())->toBe($second['occurrence']->ends_at?->toDateString())
        ->and($occurrenceQueries)->toBeEmpty();
});

it('uses the nearest upcoming group occurrence in event listings and API date filters and sorting', function (): void {
    $institution = publicOccurrenceGroupingInstitution();
    $first = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Completed Earlier Occurrence',
            'event_date' => now()->addDays(8)->toDateString(),
        ]),
        request: publicOccurrenceGroupingRequest(),
    );
    DB::table('events')->where('id', $first['event']->getKey())->update([
        'status' => 'approved',
        'published_at' => now(),
        'visibility' => EventVisibility::Public->value,
    ]);

    $nextStartDate = now()->addDays(16)->toDateString();
    $second = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Next Upcoming Occurrence',
            'event_date' => $nextStartDate,
        ]),
        request: publicOccurrenceGroupingRequest(),
    );
    DB::table('event_occurrences')->where('id', $first['occurrence']->getKey())->update([
        'starts_at' => now()->subDay(),
        'status' => 'completed',
    ]);
    DB::table('event_occurrences')->where('id', $second['occurrence']->getKey())->update([
        'status' => 'published',
        'visibility' => EventVisibility::Public->value,
    ]);

    $laterEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDays(24),
    ]);
    $minimumStart = now()->addDays(15);

    $listedEvents = Event::query()
        ->where('status', 'approved')
        ->where('visibility', EventVisibility::Public->value)
        ->where('starts_at', '>=', $minimumStart)
        ->orderBy('starts_at')
        ->get();

    $response = $this->getJson('/api/v1/events?filter[starts_after]='.now()->addDays(15)->toDateString().'&sort=starts_at')
        ->assertOk();
    $apiEventIds = collect($response->json('data'))->pluck('id')->map(strval(...))->all();

    expect($second['event']->getKey())->toBe($first['event']->getKey())
        ->and($first['event']->fresh()->starts_at?->toDateString())->toBe($nextStartDate)
        ->and($listedEvents->pluck('id')->map(strval(...))->all())->toBe([
            (string) $first['event']->getKey(),
            (string) $laterEvent->getKey(),
        ])
        ->and($apiEventIds)->toBe([
            (string) $first['event']->getKey(),
            (string) $laterEvent->getKey(),
        ]);
});

it('matches the canonical parent identity and keeps each prayer expression on its occurrence', function (): void {
    $institution = publicOccurrenceGroupingInstitution();
    $first = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Shared Topic',
            'event_date' => now()->addDays(8)->toDateString(),
        ]),
        request: publicOccurrenceGroupingRequest(),
    );

    $event = $first['event'];
    $occurrence = $first['occurrence'];
    $second = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'New Canonical Matched Topic',
            'event_date' => now()->addDays(16)->toDateString(),
        ]),
        request: publicOccurrenceGroupingRequest(),
    );

    expect($second['event']->getKey())->toBe($event->getKey())
        ->and($second['parent_created'])->toBeFalse()
        ->and($event->fresh()->occurrences()->count())->toBe(2)
        ->and($occurrence->fresh()->title)->toBe('Shared Topic')
        ->and(EventTimeExpression::query()->where('event_occurrence_id', $occurrence->getKey())->sole()->anchor_code)->toBe('maghrib')
        ->and(EventTimeExpression::query()->where('event_occurrence_id', $second['occurrence']->getKey())->sole()->anchor_code)->toBe('maghrib')
        ->and(EventTimeExpression::query()->where('event_id', $event->getKey())->whereNull('event_occurrence_id')->count())->toBe(0);
});

it('does not reuse a private or terminal parent candidate', function (): void {
    $institution = publicOccurrenceGroupingInstitution();
    $basePayload = fn (string $title): array => publicOccurrenceGroupingPayload($institution, [
        'title' => $title,
        'event_date' => now()->addDays(8)->toDateString(),
    ]);

    $private = app(SubmitEventRequestHandler::class)->handle(
        state: $basePayload('Private Parent'),
        request: publicOccurrenceGroupingRequest(),
    );
    DB::table('events')->where('id', $private['event']->getKey())->update([
        'status' => 'approved',
        'visibility' => 'private',
    ]);

    $terminal = app(SubmitEventRequestHandler::class)->handle(
        state: $basePayload('Public Parent'),
        request: publicOccurrenceGroupingRequest(),
    );
    DB::table('events')->where('id', $terminal['event']->getKey())->update(['status' => 'cancelled']);

    $fresh = app(SubmitEventRequestHandler::class)->handle(
        state: $basePayload('Fresh Parent'),
        request: publicOccurrenceGroupingRequest(),
    );

    expect($terminal['event']->getKey())->not->toBe($private['event']->getKey())
        ->and($fresh['event']->getKey())->not->toBe($private['event']->getKey())
        ->and($fresh['event']->getKey())->not->toBe($terminal['event']->getKey());
});

it('matches an existing ordinary event from its canonical institution category and prayer expression', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole(Role::findOrCreate('admin', 'web'));

    $institution = publicOccurrenceGroupingInstitution();
    $institution->members()->syncWithoutDetaching([$admin->getKey()]);
    $existing = Event::factory()->create([
        'title' => 'Existing Kuliah Topic',
        'institution_id' => $institution->getKey(),
        'status' => 'approved',
        'published_at' => now(),
        'visibility' => EventVisibility::Public->value,
        'starts_at' => now()->addDays(8),
    ]);
    app(SyncEventClassificationsAction::class)->handle($existing, [
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
    ]);
    EventTimeExpression::query()->where('event_id', $existing->getKey())->delete();
    EventTimeExpression::query()->create([
        'event_id' => $existing->getKey(),
        'event_occurrence_id' => null,
        'event_session_id' => null,
        'time_mode' => 'prayer_relative',
        'anchor_type' => 'prayer',
        'anchor_code' => 'maghrib',
        'relation' => 'after',
        'offset_minutes' => 5,
        'display_label' => EventPrayerTime::SelepasMaghrib->getLabel(),
    ]);
    $originalOccurrenceId = (string) $existing->primaryOccurrence()->value('id');

    $result = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'A Different Contribution Topic',
            'event_date' => now()->addDays(16)->toDateString(),
        ]),
        request: publicOccurrenceGroupingRequest(),
        submitter: $admin,
        scopedInstitutionId: (string) $institution->getKey(),
    );

    expect($result['event']->getKey())->toBe($existing->getKey())
        ->and($result['parent_created'])->toBeFalse()
        ->and($result['event']->metadata['public_submission_group']['prayer_slot'])->toBe(EventPrayerTime::SelepasMaghrib->value)
        ->and($result['event']->occurrences()->count())->toBe(2)
        ->and((string) $result['event']->primaryOccurrence()->value('id'))->toBe($originalOccurrenceId)
        ->and($result['occurrence']->title)->toBe('A Different Contribution Topic')
        ->and(EventSubmission::query()->where('event_occurrence_id', $result['occurrence']->getKey())->exists())->toBeTrue();
});

it('does not adopt an existing parent with multiple canonical prayer slots', function (): void {
    $institution = publicOccurrenceGroupingInstitution();
    $existing = Event::factory()->create([
        'title' => 'Mixed Prayer Programme',
        'institution_id' => $institution->getKey(),
        'status' => 'approved',
        'published_at' => now(),
        'visibility' => EventVisibility::Public->value,
        'starts_at' => now()->addDays(8),
    ]);
    app(SyncEventClassificationsAction::class)->handle($existing, [
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
    ]);

    $occurrence = $existing->primaryOccurrence;
    $occurrence->update(['status' => 'published', 'visibility' => EventVisibility::Public->value]);

    EventTimeExpression::query()->create([
        'event_id' => $existing->getKey(),
        'event_occurrence_id' => null,
        'event_session_id' => null,
        'time_mode' => 'prayer_relative',
        'anchor_type' => 'prayer',
        'anchor_code' => 'maghrib',
        'relation' => 'after',
        'offset_minutes' => 0,
        'display_label' => EventPrayerTime::SelepasMaghrib->getLabel(),
    ]);
    EventTimeExpression::query()->create([
        'event_id' => $existing->getKey(),
        'event_occurrence_id' => $occurrence->getKey(),
        'event_session_id' => null,
        'time_mode' => 'prayer_relative',
        'anchor_type' => 'prayer',
        'anchor_code' => 'fajr',
        'relation' => 'after',
        'offset_minutes' => 0,
        'display_label' => EventPrayerTime::SelepasSubuh->getLabel(),
    ]);

    $result = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Maghrib Contribution',
            'event_date' => now()->addDays(16)->toDateString(),
        ]),
        request: publicOccurrenceGroupingRequest(),
    );

    expect($result['event']->getKey())->not->toBe($existing->getKey())
        ->and($result['parent_created'])->toBeTrue()
        ->and($existing->occurrences()->count())->toBe(1);
});

it('renders the selected occurrence submission content on its public detail page and API payload', function (): void {
    $institution = publicOccurrenceGroupingInstitution();
    $speaker = Person::factory()->create([
        'name' => 'Occurrence Speaker Only',
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);
    $organizer = Person::factory()->create([
        'name' => 'Occurrence Organizer Only',
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);
    $reference = Reference::factory()->create(['title' => 'Occurrence Reference Only', 'status' => 'verified']);

    $result = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Occurrence Specific Topic',
            'description' => 'Occurrence specific description.',
            'persons' => [$speaker->getKey()],
            'primary_organizer_id' => $organizer->getKey(),
            'references' => [$reference->getKey()],
            'domain_tags' => [$this->domainTag->getKey()],
        ]),
        request: publicOccurrenceGroupingRequest(),
    );
    $event = $result['event'];
    $occurrence = $result['occurrence'];

    DB::table('events')->where('id', $event->getKey())->update([
        'status' => 'approved',
        'published_at' => now(),
        'visibility' => 'public',
    ]);
    $event->refresh();
    $occurrence->refresh();

    $this->get(route('events.occurrence', ['event' => $event, 'occurrenceSlug' => $occurrence->slug]))
        ->assertOk()
        ->assertSee('Occurrence Specific Topic')
        ->assertSee('Occurrence specific description.')
        ->assertSee('Occurrence Speaker Only')
        ->assertSee('Occurrence Organizer Only')
        ->assertSee('Occurrence Reference Only')
        ->assertSee('Wanita')
        ->assertSee('Dewasa')
        ->assertSee('Malay')
        ->assertDontSee('Semua (Lelaki &amp; Wanita)')
        ->assertDontSee('Semua Peringkat Umur')
        ->assertDontSee('Mesra kanak-kanak');

    $publicOccurrenceUrl = route('events.occurrence', [
        'event' => $event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $occurrence->slug, title: $occurrence->title, id: (string) $occurrence->getKey()),
    ]);
    $this->withSession([
        'event_auto_approved' => true,
        'event_occurrence_id' => $occurrence->getKey(),
        'event_occurrence_pending_review' => false,
        'event_occurrence_slug' => $occurrence->slug,
        'event_occurrence_status' => (string) $occurrence->status,
        'event_occurrence_visibility' => (string) $occurrence->visibility,
        'event_slug' => $event->slug,
        'event_status' => (string) $event->status,
        'event_visibility' => EventVisibility::Public->value,
        'event_title' => $event->title,
    ])->get(route('submit-event.success'))
        ->assertOk()
        ->assertSee('href="'.$publicOccurrenceUrl.'"', false)
        ->assertDontSee('href="'.route('events.show', $event).'"', false);

    $payload = EventPayloadData::fromModel($event->fresh())->toArray();

    expect($payload['title'])->toBe($event->title)
        ->and($payload['description'])->toBe('Occurrence specific description.')
        ->and($payload['gender'])->toBe(EventGenderRestriction::WomenOnly->value)
        ->and($payload['age_group'])->toBe([EventAgeGroup::Adults->value])
        ->and($payload['children_allowed'])->toBeFalse()
        ->and($payload['is_muslim_only'])->toBeTrue()
        ->and($payload['languages'])->toHaveCount(1)
        ->and($payload['references'])->toHaveCount(1)
        ->and($payload['prayer_offset'])->toBe(5)
        ->and($payload['display_occurrence']['id'])->toBe((string) $occurrence->getKey())
        ->and($payload['display_occurrence']['prayer_offset'])->toBe(5)
        ->and($payload['display_occurrence']['people'][0]['name'])->toBe('Occurrence Speaker Only')
        ->and($payload['display_occurrence']['organizer']['id'])->toBe((string) $organizer->getKey())
        ->and($payload['display_occurrence']['organizer']['type'])->toBe('person')
        ->and($payload['display_occurrence']['organizer']['name'])->toBe('Occurrence Organizer Only')
        ->and($result['event']->institution_id)->toBe((string) $institution->getKey());
});

it('filters public occurrence speakers, references and prayer slots while excluding draft occurrence data', function (): void {
    $this->seed(RoleSeeder::class);
    $institution = publicOccurrenceGroupingInstitution();
    $publicSpeaker = Person::factory()->create(['status' => 'verified', 'allow_public_event_submission' => true]);
    $draftSpeaker = Person::factory()->create(['status' => 'verified', 'allow_public_event_submission' => true]);
    $publicReference = Reference::factory()->create(['title' => 'Public Occurrence Source', 'status' => 'verified']);
    $draftReference = Reference::factory()->create(['title' => 'Draft Occurrence Source', 'status' => 'verified']);

    $public = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Public Prayer Slot Submission',
            'persons' => [$publicSpeaker->getKey()],
            'references' => [$publicReference->getKey()],
        ]),
        request: publicOccurrenceGroupingRequest(),
    );
    DB::table('events')->where('id', $public['event']->getKey())->update([
        'status' => 'approved',
        'published_at' => now(),
        'visibility' => 'public',
    ]);
    $public['event']->refresh();

    $draft = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Draft Prayer Slot Submission',
            'persons' => [$draftSpeaker->getKey()],
            'references' => [$draftReference->getKey()],
        ]),
        request: publicOccurrenceGroupingRequest(),
    );

    expect($draft['event']->getKey())->toBe($public['event']->getKey())
        ->and((string) $draft['occurrence']->status)->toBe(EventOccurrence::DRAFT)
        ->and((string) $draft['occurrence']->visibility)->toBe(Event::PRIVATE);

    $matchingEventIds = function (string $filter, string $value): array {
        $response = $this->getJson('/api/v1/events?filter['.$filter.']='.$value)->assertOk();

        return collect($response->json('data'))->pluck('id')->all();
    };

    expect($matchingEventIds('person', (string) $publicSpeaker->getKey()))->toContain((string) $public['event']->getKey())
        ->and($matchingEventIds('reference_ids', (string) $publicReference->getKey()))->toContain((string) $public['event']->getKey())
        ->and($matchingEventIds('prayer_time', 'Selepas+Maghrib'))->toContain((string) $public['event']->getKey());

    $this->get(route('references.show', $publicReference))
        ->assertOk()
        ->assertSee('Public Prayer Slot Submission')
        ->assertDontSee('Draft Prayer Slot Submission');

    DB::table('event_occurrences')->where('id', $public['occurrence']->getKey())->update([
        'status' => EventOccurrence::DRAFT,
        'visibility' => Event::PRIVATE,
    ]);

    expect($matchingEventIds('person', (string) $draftSpeaker->getKey()))->not->toContain((string) $public['event']->getKey())
        ->and($matchingEventIds('reference_ids', (string) $draftReference->getKey()))->not->toContain((string) $public['event']->getKey())
        ->and($matchingEventIds('prayer_time', 'Selepas+Maghrib'))->not->toContain((string) $public['event']->getKey());
});

it('creates different parents for institution, category, prayer direction and custom-time mismatches', function (): void {
    $firstInstitution = publicOccurrenceGroupingInstitution();
    $otherInstitution = publicOccurrenceGroupingInstitution('Masjid Seri Kembangan');
    $speaker = Person::factory()->create(['status' => 'verified', 'allow_public_event_submission' => true]);
    $base = [
        'persons' => [$speaker->getKey()],
        'event_date' => now()->addDays(8)->toDateString(),
    ];

    $sameInstitutionAndSlot = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($firstInstitution, $base + ['title' => 'First']),
        request: publicOccurrenceGroupingRequest(),
    );
    $differentCategory = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($firstInstitution, $base + [
            'title' => 'Forum',
            'event_category_ids' => [eventCategoryId('forum_diskusi')],
        ]),
        request: publicOccurrenceGroupingRequest(),
    );
    $differentPrayerDirection = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($firstInstitution, $base + [
            'title' => 'Before Maghrib',
            'prayer_time' => EventPrayerTime::SebelumMaghrib->value,
        ]),
        request: publicOccurrenceGroupingRequest(),
    );
    $differentInstitution = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($otherInstitution, $base + ['title' => 'Other Mosque']),
        request: publicOccurrenceGroupingRequest(),
    );
    $customTime = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($firstInstitution, $base + [
            'title' => 'Custom Clock',
            'prayer_time' => EventPrayerTime::LainWaktu->value,
            'custom_time' => '20:15',
        ]),
        request: publicOccurrenceGroupingRequest(),
    );
    $secondCustomTime = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($firstInstitution, $base + [
            'title' => 'Another Custom Clock',
            'prayer_time' => EventPrayerTime::LainWaktu->value,
            'custom_time' => '20:15',
        ]),
        request: publicOccurrenceGroupingRequest(),
    );

    expect(collect([
        $sameInstitutionAndSlot['event']->getKey(),
        $differentCategory['event']->getKey(),
        $differentPrayerDirection['event']->getKey(),
        $differentInstitution['event']->getKey(),
        $customTime['event']->getKey(),
        $secondCustomTime['event']->getKey(),
    ])->unique())->toHaveCount(6)
        ->and($differentCategory['grouped'])->toBeTrue()
        ->and($differentPrayerDirection['grouped'])->toBeTrue()
        ->and($differentInstitution['grouped'])->toBeTrue()
        ->and($customTime['grouped'])->toBeFalse()
        ->and($secondCustomTime['grouped'])->toBeFalse()
        ->and(EventPayloadData::fromModel($differentPrayerDirection['event']->fresh())->toArray()['prayer_offset'])->toBe(-15)
        ->and(EventPayloadData::fromModel($differentPrayerDirection['event']->fresh())->toArray()['display_occurrence']['prayer_offset'])->toBe(-15);
});

it('stores Tarawih as a label-only occurrence and does not group it with Isyak', function (): void {
    $institution = publicOccurrenceGroupingInstitution();
    $speaker = Person::factory()->create(['status' => 'verified', 'allow_public_event_submission' => true]);
    $base = [
        'persons' => [$speaker->getKey()],
        'event_date' => now()->addDays(8)->toDateString(),
    ];

    $tarawih = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, array_merge($base, [
            'title' => 'Tarawih',
            'event_date' => '2027-02-10',
            'prayer_time' => EventPrayerTime::SelepasTarawih->value,
        ])),
        request: publicOccurrenceGroupingRequest(),
    );
    $isyak = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, $base + [
            'title' => 'Isyak',
            'prayer_time' => EventPrayerTime::SelepasIsyak->value,
        ]),
        request: publicOccurrenceGroupingRequest(),
    );
    $tarawihExpression = EventTimeExpression::query()
        ->where('event_occurrence_id', $tarawih['occurrence']->getKey())
        ->sole();
    $tarawihPayload = EventPayloadData::fromModel($tarawih['event']->fresh())->toArray();

    expect($tarawih['event']->getKey())->not->toBe($isyak['event']->getKey())
        ->and($tarawihExpression->anchor_code)->toBeNull()
        ->and($tarawihExpression->display_label)->toBe(EventPrayerTime::SelepasTarawih->getLabel())
        ->and($tarawihExpression->metadata['submission_group']['prayer_slot'])->toBe(EventPrayerTime::SelepasTarawih->value)
        ->and($tarawihPayload['prayer_reference'])->toBeNull()
        ->and($tarawihPayload['prayer_display_text'])->toBe(EventPrayerTime::SelepasTarawih->getLabel())
        ->and($tarawihPayload['prayer_offset'])->toBe(60)
        ->and($isyak['occurrence']->timeExpressions()->sole()->anchor_code)->toBe('isha');
});

it('holds appends to approved parents for occurrence review without changing the parent', function (): void {
    SignalsConsentFixture::grant();

    $institution = publicOccurrenceGroupingInstitution();
    $speaker = Person::factory()->create(['status' => 'verified', 'allow_public_event_submission' => true]);
    $firstDate = now()->addDays(5)->toDateString();
    $secondDate = now()->addDays(10)->toDateString();

    $first = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Approved Parent Date',
            'event_date' => $firstDate,
            'persons' => [$speaker->getKey()],
        ]),
        request: publicOccurrenceGroupingRequest(),
    );
    $event = $first['event'];
    DB::table('events')->where('id', $event->getKey())->update(['status' => 'approved']);
    $event->refresh();
    $registrationMode = $event->registration_mode;
    $accessPolicy = $event->accessPolicy()->firstOrFail()->only(['registration_required', 'walk_in_allowed']);

    $submitter = User::factory()->create();
    $second = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Awaiting Review Date',
            'description' => 'Awaiting review only.',
            'event_date' => $secondDate,
            'persons' => [$speaker->getKey()],
        ]),
        request: publicOccurrenceGroupingRequest(),
        submitter: $submitter,
    );
    $occurrence = $second['occurrence']->fresh();
    $submission = $second['submission']->fresh();
    $firstOccurrence = $first['occurrence']->fresh();

    expect($second['event']->getKey())->toBe($event->getKey())
        ->and($second['occurrence_pending_review'])->toBeTrue()
        ->and((string) $second['event']->fresh()->status)->toBe('approved')
        ->and((string) $occurrence->status)->toBe(EventOccurrence::DRAFT)
        ->and((string) $occurrence->visibility)->toBe(Event::PRIVATE)
        ->and((string) $submission->status)->toBe('pending')
        ->and($occurrence->metadata['public_submission']['requested_visibility'])->toBe(EventVisibility::Public->value)
        ->and($firstOccurrence->title)->toBe('Approved Parent Date')
        ->and($second['event']->fresh()->registration_mode)->toBe($registrationMode)
        ->and($second['event']->fresh()->accessPolicy()->firstOrFail()->only(['registration_required', 'walk_in_allowed']))->toBe($accessPolicy)
        ->and(fn () => app(OccurrenceSubmissionReviews::class)->approve(
            (string) $submission->getKey(),
            $submitter->getMorphClass(),
            (string) $submitter->getKey(),
        ))->toThrow(AuthorizationException::class)
        ->and((string) $submission->fresh()->status)->toBe('pending')
        ->and((string) $occurrence->fresh()->status)->toBe(EventOccurrence::DRAFT);

    $firstOccurrence->forceFill(['starts_at' => now()->subDays(1)])->save();
    $moderator = User::factory()->create();

    app(OccurrenceSubmissionReviews::class)->approve(
        (string) $submission->getKey(),
        $moderator->getMorphClass(),
        (string) $moderator->getKey(),
        'Schedule and venue verified.',
    );

    $reviewLog = EventSubmissionLog::query()
        ->where('event_submission_id', $submission->getKey())
        ->where('action', 'occurrence_approved')
        ->sole();
    $signalEvent = SignalEvent::query()
        ->where('event_name', 'moderation.event.occurrence_approved')
        ->latest('occurred_at')
        ->firstOrFail();

    expect((string) $event->fresh()->status)->toBe('approved')
        ->and((string) $event->fresh()->starts_at)->toBe((string) $occurrence->fresh()->starts_at)
        ->and((string) $submission->fresh()->status)->toBe('approved')
        ->and((string) $occurrence->fresh()->status)->toBe(EventOccurrence::SCHEDULED)
        ->and((string) $occurrence->fresh()->visibility)->toBe(Event::PUBLIC)
        ->and((string) $reviewLog->performed_by_id)->toBe((string) $moderator->getKey())
        ->and($reviewLog->metadata['event_occurrence_id'])->toBe((string) $occurrence->getKey())
        ->and(data_get($signalEvent->properties, 'event_occurrence_id'))->toBe((string) $occurrence->getKey());
});

it('rejects an appended occurrence with actor, review reason and outcome telemetry', function (): void {
    SignalsConsentFixture::grant();

    $institution = publicOccurrenceGroupingInstitution();
    $first = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Approved Parent for Rejection',
            'event_date' => now()->addDays(6)->toDateString(),
        ]),
        request: publicOccurrenceGroupingRequest(),
    );
    DB::table('events')->where('id', $first['event']->getKey())->update(['status' => 'approved']);

    $result = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Occurrence to Reject',
            'event_date' => now()->addDays(12)->toDateString(),
        ]),
        request: publicOccurrenceGroupingRequest(),
    );
    $moderator = User::factory()->create();

    app(OccurrenceSubmissionReviews::class)->reject(
        (string) $result['submission']->getKey(),
        $moderator->getMorphClass(),
        (string) $moderator->getKey(),
        'inaccurate_details',
        'The submitted time could not be verified.',
    );

    $submission = $result['submission']->fresh();
    $occurrence = $result['occurrence']->fresh();
    $reviewLog = EventSubmissionLog::query()
        ->where('event_submission_id', $submission->getKey())
        ->where('action', 'occurrence_rejected')
        ->sole();
    $signalEvent = SignalEvent::query()
        ->where('event_name', 'moderation.event.occurrence_rejected')
        ->latest('occurred_at')
        ->firstOrFail();

    expect((string) $result['event']->fresh()->status)->toBe('approved')
        ->and((string) $submission->status)->toBe('rejected')
        ->and($submission->review_reason)->toBe('inaccurate_details')
        ->and($submission->review_notes)->toBe('The submitted time could not be verified.')
        ->and((string) $occurrence->status)->toBe('archived')
        ->and($occurrence->status_reason)->toBe('The submitted time could not be verified.')
        ->and((string) $reviewLog->performed_by_id)->toBe((string) $moderator->getKey())
        ->and($reviewLog->metadata['reason_code'])->toBe('inaccurate_details')
        ->and(data_get($signalEvent->properties, 'event_occurrence_id'))->toBe((string) $occurrence->getKey())
        ->and(data_get($signalEvent->properties, 'reason_code'))->toBe('inaccurate_details');
});

it('rolls back public submissions when required writes are vetoed', function (string $stage, string $message): void {
    $institution = publicOccurrenceGroupingInstitution();
    $counts = [Event::query()->count(), EventOccurrence::query()->count(), EventSubmission::query()->count()];

    match ($stage) {
        'parent' => Event::creating(static fn (): bool => false),
        'schedule' => Event::saving(static fn (Event $event): ?bool => $event->exists ? false : null),
        'policy' => EventAccessPolicy::saving(static fn (): bool => false),
        'contact' => ContactMethod::creating(static fn (): bool => false),
    };

    expect(fn () => app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution),
        request: publicOccurrenceGroupingRequest(),
    ))->toThrow(RuntimeException::class, $message)
        ->and([Event::query()->count(), EventOccurrence::query()->count(), EventSubmission::query()->count()])->toBe($counts);
})->with([
    'parent' => ['parent', 'Event parent was not created.'],
    'schedule' => ['schedule', 'Event schedule kind was not saved.'],
    'policy' => ['policy', 'Event access policy was not saved.'],
    'contact' => ['contact', 'Submitter contact was not created.'],
]);

it('rolls back direct event submission persistence when the schedule write is vetoed', function (): void {
    $institution = publicOccurrenceGroupingInstitution();
    $counts = [Event::query()->count(), EventOccurrence::query()->count(), EventSubmission::query()->count()];
    $input = new EventSubmissionInput(
        state: publicOccurrenceGroupingPayload($institution),
        startsAt: now()->addDays(8)->toDateTimeString(),
        endsAt: null,
        timezone: 'Asia/Kuala_Lumpur',
        primaryOrganizerKind: EventSubmissionOrganizerKind::Institution,
        primaryOrganizerId: (string) $institution->getKey(),
        targetInstitutionId: (string) $institution->getKey(),
        targetVenueId: null,
        prayerTime: EventPrayerTime::SelepasMaghrib->value,
        prayerReference: 'maghrib',
        prayerOffset: 5,
        prayerDisplayText: EventPrayerTime::SelepasMaghrib->getLabel(),
        autoApproved: false,
        sessionSubmission: false,
        submitterId: null,
        eventContainerId: null,
        personSlugSegments: [],
    );

    Event::saving(static fn (Event $event): ?bool => $event->exists ? false : null);

    expect(fn () => app(EventSubmissions::class)->persistNew($input))
        ->toThrow(RuntimeException::class, 'Event schedule kind was not saved.')
        ->and([Event::query()->count(), EventOccurrence::query()->count(), EventSubmission::query()->count()])->toBe($counts);
});

it('rejects completion with a submission belonging to another event', function (): void {
    $institution = publicOccurrenceGroupingInstitution();
    $result = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution),
        request: publicOccurrenceGroupingRequest(),
    );
    $other = Event::factory()->create();
    $submission = $result['submission'];
    $contactCount = $submission->contactMethods()->count();

    expect(fn () => app(EventSubmissions::class)->completeWrites(
        eventId: (string) $other->getKey(),
        submissionId: (string) $submission->getKey(),
        state: ['submitter_email' => 'wrong-event@example.com'],
        storeSubmitterContacts: true,
        sessionSubmission: false,
        parentCreated: false,
        autoApproved: false,
    ))->toThrow(RuntimeException::class, 'does not exist')
        ->and($submission->contactMethods()->count())->toBe($contactCount);
});

/**
 * Submits two grouped contributions to one pending parent.
 *
 * @return array{event: Event, first_submission: EventSubmission, second_submission: EventSubmission, second_occurrence: EventOccurrence}
 */
function publicOccurrenceGroupingPendingParent(): array
{
    $institution = publicOccurrenceGroupingInstitution();
    $first = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Pending Parent First Date',
            'event_date' => now()->addDays(5)->toDateString(),
        ]),
        request: publicOccurrenceGroupingRequest(),
    );
    $second = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Pending Parent Second Date',
            'description' => 'Second grouped contribution.',
            'event_date' => now()->addDays(9)->toDateString(),
        ]),
        request: publicOccurrenceGroupingRequest(),
        submitter: User::factory()->create(),
    );

    return [
        'event' => $first['event'],
        'first_submission' => $first['submission'],
        'second_submission' => $second['submission'],
        'second_occurrence' => $second['occurrence'],
    ];
}

function publicOccurrenceGroupingModerator(): User
{
    $moderator = User::factory()->create();
    Authz::withScope(null, function () use ($moderator): void {
        Role::findOrCreate('moderator', 'web');
        $moderator->syncRoles(['moderator']);
    }, $moderator);

    return $moderator;
}

/**
 * @return array<string, EventApprovalRequest>
 */
function publicOccurrenceGroupingRequests(EventSubmission $first, EventSubmission $second): array
{
    $morphType = (new (ModelResolver::submissionClass()))->getMorphClass();

    return [
        'first' => EventApprovalRequest::query()->where('approvable_type', $morphType)->where('approvable_id', (string) $first->getKey())->sole(),
        'second' => EventApprovalRequest::query()->where('approvable_type', $morphType)->where('approvable_id', (string) $second->getKey())->sole(),
    ];
}

it('classifies grouped appends to a pending parent as initial event submissions and approves the whole parent', function (): void {
    ['event' => $event, 'first_submission' => $firstSubmission, 'second_submission' => $secondSubmission, 'second_occurrence' => $secondOccurrence] = publicOccurrenceGroupingPendingParent();
    $requests = publicOccurrenceGroupingRequests($firstSubmission, $secondSubmission);

    expect((string) $secondSubmission->fresh()->event_id)->toBe((string) $event->getKey())
        ->and((string) $event->fresh()->status)->toBe('pending')
        ->and((string) $secondOccurrence->fresh()->status)->toBe(EventOccurrence::SCHEDULED)
        ->and(data_get($secondSubmission->fresh()->submission_data, 'submission_kind'))->toBe('event')
        ->and($requests['first']->status)->toBe('pending')
        ->and($requests['second']->status)->toBe('pending')
        ->and($requests['first']->metadata['submission_kind'])->toBe('event')
        ->and($requests['second']->metadata['submission_kind'])->toBe('event');

    app(EventApprovalWorkflow::class)->approve(
        (string) $requests['second']->getKey(),
        publicOccurrenceGroupingModerator(),
        'Grouped parent verified.',
    );

    expect((string) $event->fresh()->status)->toBe('approved')
        ->and((string) $firstSubmission->fresh()->status)->toBe('approved')
        ->and((string) $secondSubmission->fresh()->status)->toBe('approved')
        ->and($requests['first']->fresh()->status)->toBe('approved')
        ->and($requests['second']->fresh()->status)->toBe('approved');
});

it('rejects the whole pending parent when a grouped append request is rejected', function (): void {
    ['event' => $event, 'first_submission' => $firstSubmission, 'second_submission' => $secondSubmission] = publicOccurrenceGroupingPendingParent();
    $requests = publicOccurrenceGroupingRequests($firstSubmission, $secondSubmission);

    app(EventApprovalWorkflow::class)->reject(
        (string) $requests['first']->getKey(),
        publicOccurrenceGroupingModerator(),
        'inaccurate_details',
        'Grouped details could not be verified.',
    );

    expect((string) $event->fresh()->status)->toBe('rejected')
        ->and((string) $firstSubmission->fresh()->status)->toBe('rejected')
        ->and((string) $secondSubmission->fresh()->status)->toBe('rejected')
        ->and($requests['first']->fresh()->status)->toBe('rejected')
        ->and($requests['first']->fresh()->reason)->toBe('inaccurate_details')
        ->and($requests['second']->fresh()->status)->toBe('rejected');
});

it('auto-publishes an authorized grouped occurrence append without creating a pending approval request', function (): void {
    $institution = publicOccurrenceGroupingInstitution();
    $submitter = User::factory()->create();
    addTestMember($institution, $submitter, MemberRole::Admin);

    $first = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Authorized Grouped First',
            'event_date' => now()->addDays(8)->toDateString(),
        ]),
        request: publicOccurrenceGroupingRequest(),
        submitter: $submitter,
        scopedInstitutionId: (string) $institution->getKey(),
    );

    expect((string) $first['event']->fresh()->status)->toBe('approved');

    $second = app(SubmitEventRequestHandler::class)->handle(
        state: publicOccurrenceGroupingPayload($institution, [
            'title' => 'Authorized Grouped Second',
            'description' => 'Second authorized grouped occurrence.',
            'event_date' => now()->addDays(10)->toDateString(),
        ]),
        request: publicOccurrenceGroupingRequest(),
        submitter: $submitter,
        scopedInstitutionId: (string) $institution->getKey(),
    );

    $submission = $second['submission']->fresh();
    $occurrence = $second['occurrence']->fresh();
    $morphType = (new (ModelResolver::submissionClass()))->getMorphClass();

    expect($second['parent_created'])->toBeFalse()
        ->and((string) $second['event']->getKey())->toBe((string) $first['event']->getKey())
        ->and($second['auto_approved'])->toBeTrue()
        ->and((string) $occurrence?->status)->toBe(EventOccurrence::SCHEDULED)
        ->and((string) $submission?->status)->toBe(SubmissionApproved::name())
        ->and(EventApprovalRequest::query()
            ->where('approvable_type', $morphType)
            ->where('approvable_id', (string) $submission?->getKey())
            ->where('status', 'pending')
            ->exists())->toBeFalse();
});
