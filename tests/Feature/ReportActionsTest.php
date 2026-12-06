<?php

use AIArmada\CommerceSupport\Features\Reporting\Actions\DeleteReports;
use AIArmada\CommerceSupport\Features\Reporting\Actions\ManageReportActorLifecycleAction;
use AIArmada\CommerceSupport\Features\Reporting\Actions\TransitionReport;
use AIArmada\CommerceSupport\Features\Reporting\Api\ReportStatus;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Reports\Actions\DeleteReportAction;
use App\Features\Reports\Actions\DeleteReportsAction;
use App\Features\Reports\Actions\ResolveReportCategoryOptionsAction;
use App\Features\Reports\Actions\ResolveReportEntityMetadataAction;
use App\Features\Reports\Actions\ResolveReportFormContextAction;
use App\Features\Reports\Api\ReportSubjectResolver;
use App\Features\Reports\Models\Report;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Str;

it('resolves shared report category options for public and admin report surfaces', function () {
    $categoryOptionsAction = app(ResolveReportCategoryOptionsAction::class);

    expect($categoryOptionsAction->handle('institution'))->toHaveKey('fake_institution', __('Fake institution'))
        ->and($categoryOptionsAction->handle('reference'))->toHaveKey('fake_reference', __('Fake reference'))
        ->and($categoryOptionsAction->handle('donation_channel'))->toHaveKey('donation_scam', __('Donation channel scam'))
        ->and($categoryOptionsAction->handle())->toHaveKey('cancelled_not_updated', __('Cancelled but not updated'))
        ->and($categoryOptionsAction->validKeys())->toContain('fake_reference', 'donation_scam');
});

it('resolves shared report entity metadata for api and admin report surfaces', function () {
    $entityMetadataAction = app(ResolveReportEntityMetadataAction::class);

    expect($entityMetadataAction->handle('reference'))->toMatchArray([
        'label' => __('Reference'),
    ])
        ->and($entityMetadataAction->options())->toHaveKey('donation_channel', __('Donation Channel'))
        ->and($entityMetadataAction->validKeys())->toContain('reference', 'donation_channel');
});

it('resolves report form context for public subjects through the action layer', function () {
    $institution = Institution::factory()->create();
    $event = Event::factory()->create();
    $person = Person::factory()->create([
        'name' => 'Amina binti Rashid',
    ]);

    $reportSubjects = app(ReportSubjectResolver::class);

    $institutionContext = app(ResolveReportFormContextAction::class)->handle(
        $reportSubjects->find('institution', (string) $institution->getKey()),
    );
    $eventContext = app(ResolveReportFormContextAction::class)->handle(
        $reportSubjects->find('event', (string) $event->getKey()),
    );
    $personContext = app(ResolveReportFormContextAction::class)->handle(
        $reportSubjects->find('person', (string) $person->getKey()),
    );

    expect($institutionContext['subject_label'])->toBe(__('Institution'))
        ->and($institutionContext['subject_title'])->toBe($institution->name)
        ->and($institutionContext['category_options'])->toHaveKey('fake_institution', __('Fake institution'))
        ->and($institutionContext['redirect_url'])->toBe(route('institutions.show', $institution))
        ->and($personContext['subject_title'])->toBe($person->formatted_name)
        ->and($eventContext['default_category'])->toBe('wrong_info')
        ->and($eventContext['subject_title'])->toBe($event->title)
        ->and($eventContext['redirect_url'])->toBe(route('events.show', $event));
});

it('resolves report subjects through the shared contract', function () {
    $event = Event::factory()->create([
        'title' => 'Majlis Ilmu Perdana',
    ]);

    $subject = app(ReportSubjectResolver::class)->find('event', (string) $event->getKey());

    expect($subject)->not->toBeNull()
        ->and($subject?->title)->toBe($event->title)
        ->and($subject?->publicUrl)->toBe(route('events.show', $event))
        ->and($subject?->slug)->toBe($event->slug)
        ->and(app(ReportSubjectResolver::class)->exists('event', (string) $event->getKey()))->toBeTrue();
});

it('deletes selected reports once through model lifecycle events while ignoring missing or malformed ids', function (): void {
    $this->seed(RoleSeeder::class);
    $actor = User::factory()->create();
    $actor->assignRole('super_admin');
    $reports = Report::factory()->count(3)->create();
    $ids = $reports->modelKeys();
    $deleted = [];

    EventFacade::listen('eloquent.deleted: '.Report::class, function (Report $report) use (&$deleted): void {
        $deleted[] = (string) $report->getKey();
    });

    app(DeleteReportsAction::class)->handle([$ids[0], (string) Str::uuid(), 'invalid-uuid', $ids[1], $ids[0]], $actor);

    $expectedDeleted = [$ids[0], $ids[1]];
    sort($expectedDeleted, SORT_STRING);
    sort($deleted, SORT_STRING);

    expect($deleted)->toBe($expectedDeleted)
        ->and(Report::query()->whereKey([$ids[0], $ids[1]])->exists())->toBeFalse()
        ->and(Report::query()->whereKey($ids[2])->exists())->toBeTrue();
});

it('rejects malformed report subject IDs before querying the database', function (): void {
    $subjects = app(ReportSubjectResolver::class);

    foreach ($subjects->validKeys() as $type) {
        expect($subjects->find($type, 'invalid-uuid'))->toBeNull()
            ->and($subjects->exists($type, 'invalid-uuid'))->toBeFalse();
    }
});

it('resolves selected report subjects across bounded identifier batches', function (): void {
    $institution = Institution::factory()->create();
    $id = (string) $institution->getKey();
    $ids = array_map(static fn (): string => (string) Str::uuid(), range(1, 501));
    $subjects = app(ReportSubjectResolver::class)->findMany('institution', [...$ids, $id, $id, 'invalid-uuid']);

    expect(array_keys($subjects))->toBe([$id]);
});

it('allows optional report descriptions and resolution notes to be cleared', function (): void {
    $report = Report::factory()->create([
        'report_type' => 'wrong_info',
        'status' => ReportStatus::Open,
        'message' => 'Original description',
        'resolution' => 'Original resolution',
    ]);

    $this->seed(RoleSeeder::class);
    $actor = User::factory()->create();
    $actor->assignRole('moderator');

    app(App\Features\Reports\Actions\SaveReportAction::class)->handle(['message' => null, 'resolution' => null], (string) $actor->getKey(), $report);

    expect($report->refresh()->message)->toBeNull()
        ->and($report->resolution)->toBeNull()
        ->and($report->getRawOriginal('message'))->toBeNull()
        ->and($report->getRawOriginal('resolution'))->toBeNull();
});

it('rejects malformed report updates rather than silently clearing stored values', function (string $field, mixed $value): void {
    $this->seed(RoleSeeder::class);
    $actor = User::factory()->create();
    $actor->assignRole('moderator');
    $institution = Institution::factory()->create();
    $report = Report::factory()->create([
        'reportable_type' => 'institution',
        'reportable_id' => $institution->getKey(),
        'report_type' => 'wrong_info',
        'message' => 'Preserve this description',
        'resolution' => 'Preserve this resolution',
        'status' => ReportStatus::Open,
    ]);

    expect(fn () => app(App\Features\Reports\Actions\SaveReportAction::class)->handle([$field => $value], (string) $actor->getKey(), $report))
        ->toThrow(Illuminate\Validation\ValidationException::class)
        ->and($report->refresh()->message)->toBe('Preserve this description')
        ->and($report->resolution)->toBe('Preserve this resolution');
})->with([
    ['message', ['invalid']],
    ['resolution', true],
    ['message', str_repeat('a', 2001)],
    ['reporter_id', ['invalid']],
    ['reviewed_by_id', false],
    ['reportable_id', null],
    ['report_type', null],
]);

it('rejects vetoed report persistence and deletion', function (): void {
    $report = Report::factory()->create(['status' => ReportStatus::Open]);
    $this->seed(RoleSeeder::class);
    $actor = User::factory()->create();
    $actor->assignRole('moderator');

    EventFacade::listen('eloquent.saving: '.Report::class, static fn (): bool => false);
    expect(app(TransitionReport::class)->execute((string) $report->getKey(), ReportStatus::Triaged, $actor))->toBeFalse()
        ->and($report->refresh()->getRawOriginal('status'))->toBe('open');

    $actor->assignRole('super_admin');
    EventFacade::listen('eloquent.deleting: '.Report::class, static fn (): bool => false);
    expect(fn () => app(DeleteReports::class)->execute([(string) $report->getKey()], $actor))->toThrow(RuntimeException::class, 'Report deletion was rejected.')
        ->and(Report::query()->whereKey($report->getKey())->exists())->toBeTrue();
});

it('rejects malformed report restoration identifiers before writes', function (): void {
    $actor = User::factory()->create();
    $report = Report::factory()->create(['reporter_id' => $actor->getKey(), 'reviewed_by_id' => $actor->getKey()]);
    $lifecycle = app(ManageReportActorLifecycleAction::class);

    expect(fn () => $lifecycle->restore($actor, ['reporter' => [(string) $report->getKey()], 'handler' => ['invalid']]))
        ->toThrow(InvalidArgumentException::class)
        ->and($report->refresh()->reporter_id)->toBe($actor->getKey())
        ->and($report->reviewed_by_id)->toBe($actor->getKey());
});

it('requires super admin authorization for single and bulk report deletion', function (): void {
    $this->seed(RoleSeeder::class);
    $moderator = User::factory()->create();
    $moderator->assignRole('moderator');
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $superAdmin = User::factory()->create();
    $superAdmin->assignRole('super_admin');
    $report = Report::factory()->create();
    $id = (string) $report->getKey();

    expect(fn () => app(DeleteReportAction::class)->handle($report, $moderator))->toThrow(AuthorizationException::class)
        ->and(fn () => app(DeleteReportsAction::class)->handle([$id], $admin))->toThrow(AuthorizationException::class)
        ->and($report->fresh())->not->toBeNull();

    app(DeleteReportAction::class)->handle($report, $superAdmin);

    expect($report->fresh())->toBeNull();
});
