<?php

use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Reports\Actions\DeleteReportsAction;
use App\Features\Reports\Actions\ResolveReportCategoryOptionsAction;
use App\Features\Reports\Actions\ResolveReportEntityMetadataAction;
use App\Features\Reports\Actions\ResolveReportFormContextAction;
use App\Features\Reports\Api\ReportSubjectResolver;
use App\Features\Reports\Models\Report;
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
    $reports = Report::factory()->count(3)->create();
    $ids = $reports->modelKeys();
    $deleted = [];

    EventFacade::listen('eloquent.deleted: '.Report::class, function (Report $report) use (&$deleted): void {
        $deleted[] = (string) $report->getKey();
    });

    app(DeleteReportsAction::class)->handle([$ids[0], (string) Str::uuid(), 'invalid-uuid', $ids[1], $ids[0]]);

    expect($deleted)->toBe([$ids[0], $ids[1]])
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
        'message' => 'Original description',
        'resolution' => 'Original resolution',
    ]);

    $report->fill(['description' => null, 'resolution_note' => null])->save();

    expect($report->refresh()->description)->toBeNull()
        ->and($report->resolution_note)->toBeNull()
        ->and($report->getRawOriginal('message'))->toBeNull()
        ->and($report->getRawOriginal('resolution'))->toBeNull();
});

it('rejects malformed report updates rather than silently clearing stored values', function (string $field, mixed $value): void {
    $institution = Institution::factory()->create();
    $report = Report::factory()->create([
        'entity_type' => 'institution',
        'entity_id' => $institution->getKey(),
        'report_type' => 'wrong_info',
        'message' => 'Preserve this description',
        'resolution' => 'Preserve this resolution',
        'status' => Report::STATUS_OPEN,
    ]);

    expect(fn () => app(App\Features\Reports\Actions\SaveReportAction::class)->handle([$field => $value], $report))
        ->toThrow(Illuminate\Validation\ValidationException::class)
        ->and($report->refresh()->description)->toBe('Preserve this description')
        ->and($report->resolution_note)->toBe('Preserve this resolution');
})->with([
    ['description', ['invalid']],
    ['resolution_note', true],
    ['description', str_repeat('a', 2001)],
    ['reporter_id', ['invalid']],
    ['handled_by', false],
    ['entity_id', null],
    ['category', null],
]);

it('rejects vetoed report persistence and deletion', function (): void {
    $report = Report::factory()->create(['status' => Report::STATUS_OPEN]);
    $lifecycle = app(App\Features\Reports\Contracts\ReportLifecycle::class);

    EventFacade::listen('eloquent.saving: '.Report::class, static fn (): bool => false);
    expect(fn () => $lifecycle->transition($report, 'triaged'))->toThrow(RuntimeException::class, 'Report was not persisted.')
        ->and($report->refresh()->getRawOriginal('status'))->toBe('open');

    EventFacade::listen('eloquent.deleting: '.Report::class, static fn (): bool => false);
    expect(fn () => $lifecycle->delete($report))->toThrow(RuntimeException::class, 'Report was not deleted.')
        ->and(Report::query()->whereKey($report->getKey())->exists())->toBeTrue();
});

it('ignores malformed report account identifiers before UUID queries', function (): void {
    $report = Report::factory()->create();
    $lifecycle = app(App\Features\Reports\Contracts\ReportLifecycle::class);
    $lifecycle->detachReporter($report, 'invalid');
    $lifecycle->detachHandler($report, 'invalid');
    $lifecycle->restoreReporterLinks($report, 'invalid', [(string) $report->getKey()]);
    $lifecycle->restoreHandlerLinks($report, 'invalid', [(string) $report->getKey()]);

    expect($report->refresh()->exists)->toBeTrue();
});
