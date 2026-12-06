<?php

declare(strict_types=1);

use AIArmada\Communications\Enums\NotificationFamily;
use AIArmada\Communications\Enums\NotificationPriority;
use AIArmada\Communications\Enums\NotificationTrigger;
use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Persons\Features\Affiliations\Models\Affiliation;
use AIArmada\Persons\Features\Titles\Models\Title;
use App\Features\Communications\Api\AccountNotificationPreferences;
use App\Features\Communications\Api\NotificationCatalog;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Actions\MembershipAccountStateAction;
use App\Features\Persons\Actions\SyncPersonAffiliationsAction;
use App\Features\Persons\Actions\SyncPersonNamesAction;
use App\Features\Persons\Actions\SyncPersonTitleAssignmentsAction;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Space;
use App\Features\Places\Models\Venue;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;

function measureExtractionLifecycle(string $operation, Closure $callback): void
{
    $active = true;
    $queries = 0;
    $reads = 0;
    $transactions = 0;
    $preferenceReads = 0;
    $inboxReads = 0;

    DB::listen(static function (QueryExecuted $query) use (&$active, &$queries, &$reads, &$preferenceReads, &$inboxReads): void {
        if (! $active) {
            return;
        }

        $queries++;
        if (str_starts_with(mb_strtolower(mb_ltrim($query->sql)), 'select')) {
            $reads++;
            $preferenceReads += (int) str_contains($query->sql, 'communication_preferences');
            $inboxReads += (int) (str_contains($query->sql, 'notification_inboxes') || str_contains($query->sql, 'account_inbox_snapshot_chunks'));
        }
    });
    Events::listen(TransactionBeginning::class, static function () use (&$transactions): void {
        $transactions++;
    });

    expect(DB::connection()->logging())->toBeFalse()
        ->and(app('clockwork.support')->isCollectingData())->toBeFalse();
    gc_collect_cycles();
    memory_reset_peak_usage();
    $start = memory_get_usage();

    try {
        $callback();
        $peak = memory_get_peak_usage() - $start;
    } finally {
        $active = false;
    }

    fwrite(STDOUT, 'EXTRACTION_BENCHMARK '.json_encode([
        'operation' => $operation,
        'queries' => $queries,
        'selects' => $reads,
        'transaction_beginnings' => $transactions,
        'preference_selects' => $preferenceReads,
        'inbox_selects' => $inboxReads,
        'peak_php_bytes' => $peak,
    ], JSON_THROW_ON_ERROR).PHP_EOL);
}

it('measures cold warm partial missing and complete notification preferences', function (): void {
    $user = User::factory()->create();
    $id = (string) $user->getKey();
    $preferences = app(AccountNotificationPreferences::class);
    $rules = CommunicationPreference::query()->where('recipient_id', $id)->whereNotNull('scope_type');

    (clone $rules)->delete();
    measureExtractionLifecycle('preferences_cold', fn () => $preferences->stateFor($id));
    $total = count(NotificationCatalog::families()) + count(NotificationCatalog::triggers());
    expect((clone $rules)->count())->toBe($total);

    measureExtractionLifecycle('preferences_warm', fn () => $preferences->stateFor($id));
    $single = (clone $rules)->orderBy('id')->firstOrFail();
    expect($single->delete())->toBeTrue();
    measureExtractionLifecycle('preferences_one_missing', fn () => $preferences->stateFor($id));
    expect((clone $rules)->count())->toBe($total);

    measureExtractionLifecycle('preferences_partial_save', fn () => $preferences->save($id, [
        'families' => ['event_updates' => ['enabled' => false]],
    ]));
    expect($preferences->stateFor($id)['families']['event_updates']['enabled'])->toBeFalse();

    $families = array_fill_keys(array_keys(NotificationCatalog::families()), ['enabled' => false]);
    $triggers = array_fill_keys(array_keys(NotificationCatalog::triggers()), ['enabled' => false]);
    measureExtractionLifecycle('preferences_full_save', fn () => $preferences->save($id, ['families' => $families, 'triggers' => $triggers]));
    $state = $preferences->stateFor($id);

    foreach (array_keys($families) as $family) {
        expect($state['families'][$family]['enabled'])->toBeFalse();
    }

    foreach (array_keys($triggers) as $trigger) {
        expect($state['triggers'][$trigger]['enabled'])->toBeFalse();
    }
});

it('measures full account inbox retention for both fixture sizes', function (int $count): void {
    $user = User::factory()->create();
    $id = (string) $user->getKey();

    for ($index = 0; $index < $count; $index++) {
        createTestRecord(NotificationInbox::class, [
            'recipient_type' => $user->getMorphClass(),
            'recipient_id' => $id,
            'family' => NotificationFamily::EventUpdate->value,
            'priority' => NotificationPriority::Normal->value,
            'trigger' => NotificationTrigger::EventCancelled->value,
            'title' => 'Retained notification '.$index,
            'body' => $index.':'.str_repeat('x', 65536),
        ]);
    }

    measureExtractionLifecycle('inbox_'.$count, function () use ($user, $id): void {
        expect($user->delete())->toBeTrue();
        User::restoreDeletedUser($id);
    });
    $seen = [];

    foreach (NotificationInbox::query()->where('recipient_id', $id)->lazyById(100) as $row) {
        $index = (int) strstr((string) $row->body, ':', true);
        expect($row->body)->toBe($index.':'.str_repeat('x', 65536))
            ->and($row->title)->toBe('Retained notification '.$index)
            ->and(isset($seen[$index]))->toBeFalse();
        $seen[$index] = true;
    }

    expect($seen)->toHaveCount($count)
        ->and(array_diff(range(0, $count - 1), array_keys($seen)))->toBeEmpty();
})->with([205, 605]);

it('measures membership restoration and identical replay', function (): void {
    $user = User::factory()->create();
    $id = (string) $user->getKey();
    $subjects = Institution::factory()->count(101)->create();
    $now = now();
    $rows = $subjects->map(static fn (Institution $subject): array => [
        'institution_id' => (string) $subject->getKey(),
        'user_id' => $id,
        'role' => 'viewer',
        'joined_at' => $now,
        'created_at' => $now,
        'updated_at' => $now,
    ])->all();
    $state = app(MembershipAccountStateAction::class);
    measureExtractionLifecycle('membership_20', fn () => $state->restore($id, ['institution_members' => array_slice($rows, 0, 20)]));
    expect(DB::table('institution_members')->where('user_id', $id)->count())->toBe(20);
    $state->detach($id);
    measureExtractionLifecycle('membership_101', fn () => $state->restore($id, ['institution_members' => $rows]));
    measureExtractionLifecycle('membership_replay_101', fn () => $state->restore($id, ['institution_members' => $rows]));
    expect(DB::table('institution_members')->where('user_id', $id)->where('role', 'viewer')->count())->toBe(101);
});

it('measures event space selection and verifies ordering', function (): void {
    $venue = Venue::factory()->create();
    $event = Event::factory()->create(['default_venue_id' => $venue->getKey()]);
    $ids = Space::factory()->count(8)->create()->modelKeys();

    foreach ([array_slice($ids, 0, 2), $ids] as $selection) {
        measureExtractionLifecycle('event_spaces_'.count($selection), fn () => $event->syncLocation((string) $venue->getKey(), $selection));
        expect(EventLocation::query()->where('event_id', $event->getKey())->whereNull('event_occurrence_id')->whereNull('event_session_id')->orderBy('sort_order')->pluck('venue_space_id')->all())->toBe($selection);
    }
});

it('measures person name title and affiliation synchronization', function (): void {
    $person = Person::factory()->create();
    $titles = Title::query()->orderBy('id')->limit(8)->pluck('id')->all();
    expect($titles)->toHaveCount(8);
    $titleAction = app(SyncPersonTitleAssignmentsAction::class);
    $titleAction->handleIds($person, $titles);
    $before = $person->titleAssignments()->orderBy('id')->get(['id', 'title_id', 'date_awarded'])->toArray();
    measureExtractionLifecycle('person_titles_8', fn () => $titleAction->handleIds($person, $titles));
    expect($person->titleAssignments()->orderBy('id')->get(['id', 'title_id', 'date_awarded'])->toArray())->toBe($before);

    $nameAction = app(SyncPersonNamesAction::class);

    foreach ([2, 8] as $count) {
        $names = array_map(static fn (int $index): array => ['full_name' => 'Measured name '.$index, 'is_primary' => $index === 1], range(1, $count));
        measureExtractionLifecycle('person_names_'.$count, fn () => $nameAction->handle($person, $names));
        expect($person->names()->count())->toBe($count)
            ->and($person->names()->where('is_primary', true)->count())->toBe(1);
    }

    $institutions = Institution::factory()->count(8)->create();
    $affiliations = $institutions->map(static fn (Institution $institution): array => [
        'institution_id' => (string) $institution->getKey(),
        'position' => 'Original',
    ])->all();
    $affiliationAction = app(SyncPersonAffiliationsAction::class);
    $affiliationAction->handle($person, $affiliations);
    $ids = Affiliation::query()->where('affiliatable_id', $person->getKey())->orderBy('id')->pluck('id')->all();
    $updated = array_map(static fn (array $row): array => array_replace($row, ['position' => 'Updated']), $affiliations);
    measureExtractionLifecycle('person_affiliations_8', fn () => $affiliationAction->handle($person, $updated));
    expect(Affiliation::query()->where('affiliatable_id', $person->getKey())->orderBy('id')->pluck('id')->all())->toBe($ids)
        ->and(Affiliation::query()->where('affiliatable_id', $person->getKey())->where('position', 'Updated')->count())->toBe(8);
});
