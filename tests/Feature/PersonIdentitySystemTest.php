<?php

use AIArmada\Persons\Enums\AffiliationType;
use AIArmada\Persons\Enums\AssignmentStatus;
use AIArmada\Persons\Enums\CredentialType;
use AIArmada\Persons\Enums\TitleUsagePosition;
use AIArmada\Persons\Features\Affiliations\Models\Affiliation;
use AIArmada\Persons\Features\Affiliations\Models\AffiliationRole;
use AIArmada\Persons\Features\Credentials\Models\CredentialAssignment;
use AIArmada\Persons\Features\Credentials\Models\CredentialDefinition;
use AIArmada\Persons\Features\Titles\Models\Title;
use AIArmada\Persons\Features\Titles\Models\TitleAssignment;
use AIArmada\Persons\Features\Titles\Models\TitleCategory;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Actions\CreatePersonAction;
use App\Features\Persons\Actions\SavePersonAction;
use App\Features\Persons\Actions\SyncPersonAffiliationsAction;
use App\Features\Persons\Actions\SyncPersonNamesAction;
use App\Features\Persons\Actions\SyncPersonTitleAssignmentsAction;
use App\Features\Persons\Actions\VerifyPendingPersonsAction;
use App\Features\Persons\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

it('formatted_name falls back to the bare name when no titles are assigned', function () {
    $person = Person::factory()->create([
        'name' => 'Ahmad Fauzi',
    ]);

    expect($person->formatted_name)->toBe('Ahmad Fauzi');
});

it('formats the family name after the given name and before post-nominal titles', function () {
    $person = Person::factory()->create([
        'name' => 'Ahmad',
        'family_name' => 'Rahman',
    ]);

    expect($person->formatted_name)->toBe('Ahmad Rahman');
});

it('formats the middle name between the given and family names', function () {
    $person = Person::factory()->create([
        'name' => 'Ahmad',
        'middle_name' => 'Fauzi',
        'family_name' => 'Rahman',
    ]);

    expect($person->formatted_name)->toBe('Ahmad Fauzi Rahman');
});

it('assigns a title to a person and returns it through the titleAssignments relationship', function () {
    $person = Person::factory()->create([
        'name' => 'Ahmad Fauzi',
    ]);

    $title = Title::query()->create([
        'category_id' => TitleCategory::query()->where('code', 'academic')->firstOrFail()->id,
        'name' => 'Professor',
        'short_form' => 'Prof.',
        'usage_position' => TitleUsagePosition::BeforeName,
        'sort_order' => 1,
    ]);

    TitleAssignment::query()->create([
        'titleable_type' => $person->getMorphClass(),
        'titleable_id' => $person->getKey(),
        'title_id' => $title->getKey(),
        'status' => AssignmentStatus::Active,
        'date_awarded' => now(),
    ]);

    expect($person->fresh()->titleAssignments)->toHaveCount(1)
        ->and($person->fresh()->titleAssignments->first()->title->name)->toBe('Professor');
});

it('assigns a credential to a person and returns it through the credentialAssignments relationship', function () {
    $person = Person::factory()->create([
        'name' => 'Ahmad Fauzi',
    ]);

    $credential = CredentialDefinition::query()->create([
        'name' => 'Bachelor of Islamic Studies',
        'short_form' => 'B.Isl.St.',
        'field' => 'Islamic Studies',
        'credential_type' => CredentialType::AcademicDegree->value,
    ]);

    CredentialAssignment::query()->create([
        'credentialable_type' => $person->getMorphClass(),
        'credentialable_id' => $person->getKey(),
        'credential_id' => $credential->getKey(),
        'date_obtained' => now(),
    ]);

    expect($person->fresh()->credentialAssignments)->toHaveCount(1)
        ->and($person->fresh()->credentialAssignments->first()->credential->name)->toBe('Bachelor of Islamic Studies');
});

it('creates an affiliation with an institution and assigns multiple roles', function () {
    $person = Person::factory()->create([
        'name' => 'Ahmad Fauzi',
    ]);

    $institution = Institution::factory()->create([
        'name' => 'Darul Hikmah College',
    ]);

    $affiliation = Affiliation::query()->create([
        'affiliatable_type' => $person->getMorphClass(),
        'affiliatable_id' => $person->getKey(),
        'institution_id' => $institution->getKey(),
        'affiliation_type' => AffiliationType::Employee,
        'joined_at' => now(),
        'is_primary' => true,
    ]);

    AffiliationRole::query()->create([
        'affiliation_id' => $affiliation->getKey(),
        'role_name' => 'Lecturer',
    ]);

    AffiliationRole::query()->create([
        'affiliation_id' => $affiliation->getKey(),
        'role_name' => 'Researcher',
    ]);

    $freshPerson = $person->fresh(['affiliations.roles']);

    expect($freshPerson->affiliations)->toHaveCount(1)
        ->and($freshPerson->affiliations->first()->institution_id)->toBe((string) $institution->getKey())
        ->and($freshPerson->affiliations->first()->roles)->toHaveCount(2)
        ->and($freshPerson->affiliations->first()->roles->pluck('role_name')->all())->toContain('Lecturer', 'Researcher')
        ->and($freshPerson->affiliations->first()->is_primary)->toBeTrue();
});

it('tracks the formatted_name on the searchable payload', function () {
    $person = Person::factory()->create([
        'name' => 'Ahmad Fauzi',
    ]);

    expect($person->toSearchableArray()['formatted_name'] ?? null)->toBe('Ahmad Fauzi');
});

it('verifies only selected pending people across ID batches and ignores malformed IDs', function (): void {
    $pending = Person::factory()->create(['status' => 'pending']);
    $second = Person::factory()->create(['status' => 'pending']);
    $rejected = Person::factory()->create(['status' => 'rejected']);
    $unselected = Person::factory()->create(['status' => 'pending']);
    $ids = array_map(static fn (): string => (string) Str::uuid(), range(1, 501));

    app(VerifyPendingPersonsAction::class)->handle([...$ids, (string) $pending->id, (string) $second->id, (string) $pending->id, (string) $rejected->id, 'invalid-uuid']);

    expect($pending->refresh()->status)->toBe('verified')
        ->and($pending->verified_at)->not->toBeNull()
        ->and($second->refresh()->status)->toBe('verified')
        ->and($rejected->refresh()->status)->toBe('rejected')
        ->and($unselected->refresh()->status)->toBe('pending');
});

it('preserves person names when a malformed replacement is submitted', function (): void {
    $person = Person::factory()->create();
    $action = app(SyncPersonNamesAction::class);
    $action->handle($person, [['full_name' => 'Existing name', 'is_primary' => true]]);
    $id = $person->names()->firstOrFail()->getKey();

    expect(fn () => $action->handle($person, [['full_name' => ['invalid']]]))
        ->toThrow(ValidationException::class)
        ->and(fn () => $action->handle($person, 'invalid'))
        ->toThrow(ValidationException::class)
        ->and($person->names()->pluck('id')->all())->toBe([$id]);
});

it('preserves title award dates when selecting an existing title and rejects malformed replacements', function (): void {
    $person = Person::factory()->create();
    $title = Title::query()->create([
        'category_id' => TitleCategory::query()->where('code', 'academic')->firstOrFail()->id,
        'name' => 'Audit Title',
        'short_form' => 'AT',
        'usage_position' => TitleUsagePosition::BeforeName,
        'sort_order' => 1,
    ]);
    $assignment = TitleAssignment::query()->create([
        'titleable_type' => $person->getMorphClass(),
        'titleable_id' => $person->getKey(),
        'title_id' => $title->getKey(),
        'status' => AssignmentStatus::Active,
        'date_awarded' => '2020-01-01',
    ]);
    $action = app(SyncPersonTitleAssignmentsAction::class);
    $id = (string) $title->getKey();
    $before = $assignment->refresh()->getRawOriginal('date_awarded');

    $action->handleIds($person, [$id, $id]);

    expect($person->titleAssignments()->count())->toBe(1)
        ->and($assignment->fresh()->getRawOriginal('date_awarded'))->toBe($before)
        ->and(fn () => $action->handleIds($person, ['invalid-uuid']))->toThrow(ValidationException::class)
        ->and($person->titleAssignments()->count())->toBe(1);
});

it('deletes only selected affiliations while ignoring malformed identifiers', function (): void {
    $person = Person::factory()->create();
    $other = Person::factory()->create();
    $institution = Institution::factory()->create();
    $action = app(SyncPersonAffiliationsAction::class);
    $institutionId = (string) $institution->getKey();
    $id = $action->attach($person, $institutionId, []);
    $foreign = $action->attach($other, $institutionId, []);
    $ids = array_map(static fn (): string => (string) Str::uuid(), range(1, 501));

    expect($action->deleteRecords($person, [...$ids, $id, $id, $foreign, 'invalid-uuid']))->toBe(1)
        ->and(Affiliation::query()->whereKey($id)->exists())->toBeFalse()
        ->and(Affiliation::query()->whereKey($foreign)->exists())->toBeTrue();
});

it('rolls back a newly created person when affiliations are invalid', function (): void {
    expect(fn () => app(CreatePersonAction::class)->handle([
        'name' => 'Atomic person',
        'institutions' => 'invalid',
    ]))->toThrow(ValidationException::class)
        ->and(Person::query()->where('name', 'Atomic person')->exists())->toBeFalse();
});

it('rejects vetoed person edits', function (): void {
    $actor = App\Models\User::factory()->create();
    $person = Person::factory()->create(['name' => 'Original person']);
    Person::saving(static fn (): bool => false);

    expect(fn () => SavePersonAction::run(['name' => 'Changed person'], $actor, $person))->toThrow(RuntimeException::class, 'not saved')
        ->and($person->refresh()->name)->toBe('Original person');
});

it('keeps the first selected primary name and uses the host default language', function (): void {
    $person = Person::factory()->create();
    $action = app(SyncPersonNamesAction::class);

    $action->handle($person, [
        ['full_name' => 'First', 'is_primary' => true],
        ['full_name' => 'Second', 'language_code' => 'ar', 'is_primary' => true],
    ]);

    $first = $person->names()->where('full_name', 'First')->sole();
    $second = $person->names()->where('full_name', 'Second')->sole();

    expect($first->language_code)->toBe('ms')
        ->and($first->is_primary)->toBeTrue()
        ->and($second->language_code)->toBe('ar')
        ->and($second->is_primary)->toBeFalse();

    $action->save($person, ['full_name' => 'Edited'], (string) $first->getKey());

    expect($first->fresh()->language_code)->toBe('ms')
        ->and($first->fresh()->is_primary)->toBeTrue();
});

it('preserves affiliation roles on retained records and removes them on detach', function (): void {
    $person = Person::factory()->create();
    $institution = Institution::factory()->create();
    $action = app(SyncPersonAffiliationsAction::class);
    $id = $action->attach($person, (string) $institution->getKey(), ['position' => 'Original', 'is_primary' => true]);
    $role = AffiliationRole::query()->create(['affiliation_id' => $id, 'role_name' => 'Teacher']);

    $action->handle($person, [['institution_id' => (string) $institution->getKey(), 'position' => 'Edited']]);

    expect(Affiliation::query()->findOrFail($id)->position)->toBe('Edited')
        ->and($role->fresh())->not->toBeNull()
        ->and($action->detach($person, [(string) $institution->getKey()]))->toBe(1)
        ->and($role->fresh())->toBeNull();
});

it('keeps retained title selection reads constant while preserving assignment metadata', function (): void {
    $person = Person::factory()->create();
    $titles = Title::query()->limit(8)->pluck('id')->all();
    expect($titles)->toHaveCount(8);
    $action = app(SyncPersonTitleAssignmentsAction::class);
    $action->handleIds($person, $titles);
    $before = $person->titleAssignments()->orderBy('id')->get(['id', 'title_id', 'date_awarded'])->toArray();

    $measure = static function (Closure $operation): int {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $operation();

            return count(array_filter(DB::getQueryLog(), static fn (array $query): bool => str_starts_with(mb_strtolower(mb_ltrim($query['query'])), 'select')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    };

    $reads = $measure(fn () => $action->handleIds($person, $titles));

    fwrite(STDOUT, sprintf("\nRetained title selection: 8 assignments, %d SELECTs\n", $reads));

    expect($reads)->toBeLessThanOrEqual(3)
        ->and($person->titleAssignments()->orderBy('id')->get(['id', 'title_id', 'date_awarded'])->toArray())->toBe($before);
});

it('measures name replacement reads and preserves all selected names', function (): void {
    $person = Person::factory()->create();
    $action = app(SyncPersonNamesAction::class);
    $saved = 0;
    Person::saved(static function (Person $record) use ($person, &$saved): void {
        if ($record->is($person)) {
            $saved++;
        }
    });
    $measure = static function (int $count) use ($person, $action, &$saved): int {
        $rows = array_map(static fn (int $index): array => [
            'full_name' => 'Measured name '.$index,
            'is_primary' => $index === 1,
        ], range(1, $count));

        $saved = 0;
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $action->handle($person, $rows);

            $reads = count(array_filter(DB::getQueryLog(), static fn (array $query): bool => str_starts_with(mb_strtolower(mb_ltrim($query['query'])), 'select')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        expect($saved)->toBe(1)
            ->and($person->names()->count())->toBe($count)
            ->and($person->names()->where('is_primary', true)->count())->toBe(1)
            ->and($person->fresh()->searchable_name)->toContain('measured name 1');

        return $reads;
    };

    $small = $measure(2);
    $large = $measure(8);

    fwrite(STDOUT, sprintf("\nName replacement SELECTs: 2 rows=%d; 8 rows replacing 2=%d\n", $small, $large));

    expect($small)->toBeGreaterThan(0)
        ->and($large)->toBeLessThanOrEqual(6 * $small);
});

it('reads affiliation audit rows once per snapshot and preserves the selected records', function (): void {
    $person = Person::factory()->create();
    $institutions = Institution::factory()->count(8)->create();
    $rows = $institutions->map(static fn (Institution $institution): array => [
        'institution_id' => (string) $institution->getKey(),
        'position' => 'Original',
    ])->all();
    $action = app(SyncPersonAffiliationsAction::class);
    $action->handle($person, $rows);
    $ids = Affiliation::query()->where('affiliatable_id', $person->getKey())->orderBy('id')->pluck('id')->all();

    $rows = array_map(static fn (array $row): array => array_replace($row, ['position' => 'Updated']), $rows);
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $action->handle($person, $rows);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $reads = array_filter($queries, static fn (array $query): bool => str_starts_with(mb_strtolower(mb_ltrim($query['query'])), 'select'));
    $auditReads = array_filter($reads, static fn (array $query): bool => str_contains($query['query'], 'from "affiliations"') && str_contains($query['query'], 'order by "is_primary" desc'));
    $duplicateReads = array_filter($reads, static fn (array $query): bool => str_contains($query['query'], 'select "institution_id" from "affiliations"'));

    fwrite(STDOUT, sprintf("\nAffiliation replacement: 8 rows, %d SELECTs, %d ordered audit reads\n", count($reads), count($auditReads)));

    expect($auditReads)->toHaveCount(2)
        ->and($duplicateReads)->toBeEmpty()
        ->and(Affiliation::query()->where('affiliatable_id', $person->getKey())->orderBy('id')->pluck('id')->all())->toBe($ids)
        ->and(Affiliation::query()->where('affiliatable_id', $person->getKey())->where('position', 'Updated')->count())->toBe(8);
});
