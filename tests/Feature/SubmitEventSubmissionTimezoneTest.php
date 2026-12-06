<?php

use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\EntryPoints\Livewire\Pages\SubmitEvent\Create;
use App\Features\Events\Models\Event;
use App\Features\Events\Services\SubmitEventPrefill;
use Carbon\Carbon;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

require_once __DIR__.'/../Support/SubmissionTimezoneFixtures.php';

beforeEach(function () {
    fakePrayerTimesApi();
    Cache::flush();

    $this->seed(EventRoleSeeder::class);
});

it('auto-fills the single linked timezone on mount and submits without an explicit choice', function () {
    $fixtures = submissionTimezoneFixtures();
    $malaysiaId = (string) ensureTestMalaysiaCountry()->getKey();

    $component = Livewire::test(Create::class);

    $component
        ->assertSet('data.submission_country_id', $malaysiaId)
        ->assertSet('data.submission_timezone', 'Asia/Kuala_Lumpur')
        ->assertFormFieldHidden('submission_timezone');

    setSubmitEventFormState($component, submissionTimezoneFormData($fixtures, [
        'title' => 'Single Zone Auto Event',
    ]))
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('submit-event.success'));

    $event = submittedOccurrenceByTitle('Single Zone Auto Event');

    expect($event->timezone)->toBe('Asia/Kuala_Lumpur');
});

it('requires an explicit timezone choice for multi-zone countries', function () {
    $fixtures = submissionTimezoneFixtures();
    $indonesiaId = submissionTimezoneMultiCountry();

    $component = Livewire::test(Create::class)
        ->set('data.submission_country_id', $indonesiaId);

    $component
        ->assertSet('data.submission_timezone', null)
        ->assertFormFieldVisible('submission_timezone')
        ->assertFormFieldExists('submission_timezone', function (Select $field): bool {
            expect($field->isRequired())->toBeTrue()
                ->and($field->getOptions())->toBe([
                    'Asia/Jakarta' => 'Asia/Jakarta',
                    'Asia/Jayapura' => 'Asia/Jayapura',
                ]);

            return true;
        });

    setSubmitEventFormState($component, submissionTimezoneFormData($fixtures, [
        'title' => 'Multi Zone Missing Choice',
        'submission_country_id' => $indonesiaId,
    ]))
        ->call('submit')
        ->assertHasErrors(['data.submission_timezone']);

    expect(Event::query()->where('title', 'Multi Zone Missing Choice')->exists())->toBeFalse();
});

it('collapses same-clock multi-zone countries to the preferred representative', function () {
    $fixtures = submissionTimezoneFixtures();
    $malaysiaId = (string) ensureTestAddressCountry('MY', 'Malaysia', 'MYS', ['Asia/Kuala_Lumpur', 'Asia/Kuching'], '60')->getKey();

    $component = Livewire::test(Create::class);

    $component
        ->assertSet('data.submission_country_id', $malaysiaId)
        ->assertSet('data.submission_timezone', 'Asia/Kuala_Lumpur')
        ->assertFormFieldHidden('submission_timezone');

    expect($component->instance()->clientProgressConfiguration()['multi_timezone_country_ids'])
        ->not->toContain($malaysiaId);

    $eventDate = now()->addDays(5)->format('Y-m-d');

    setSubmitEventFormState($component, submissionTimezoneFormData($fixtures, [
        'title' => 'Same Clock Auto Event',
        'submission_country_id' => $malaysiaId,
        'event_date' => $eventDate,
    ]))
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('submit-event.success'));

    $event = submittedOccurrenceByTitle('Same Clock Auto Event');

    expect($event->timezone)->toBe('Asia/Kuala_Lumpur')
        ->and($event->starts_at->timezone('Asia/Kuala_Lumpur')->format('Y-m-d H:i'))->toBe("{$eventDate} 20:00")
        ->and($event->starts_at->timezone('UTC')->format('H:i'))->toBe('12:00');
});

it('keeps the selector for seasonally diverging zones with matching current offsets', function (string $travelDate) {
    Carbon::setTestNow(Carbon::parse($travelDate, 'UTC'));

    try {
        $fixtures = submissionTimezoneFixtures();
        $americaId = (string) ensureTestAddressCountry('US', 'United States', 'USA', ['America/Denver', 'America/Phoenix'], '1')->getKey();

        if (Carbon::now('UTC')->month === 1) {
            expect(Carbon::now('America/Denver')->getOffset())
                ->toBe(Carbon::now('America/Phoenix')->getOffset());
        }

        $component = Livewire::test(Create::class)
            ->set('data.submission_country_id', $americaId);

        $component
            ->assertSet('data.submission_timezone', null)
            ->assertFormFieldVisible('submission_timezone')
            ->assertFormFieldExists('submission_timezone', function (Select $field): bool {
                expect($field->isRequired())->toBeTrue()
                    ->and($field->getOptions())->toBe([
                        'America/Denver' => 'America/Denver',
                        'America/Phoenix' => 'America/Phoenix',
                    ]);

                return true;
            });

        setSubmitEventFormState($component, submissionTimezoneFormData($fixtures, [
            'title' => 'Seasonal Divergence Requires Choice',
            'submission_country_id' => $americaId,
        ]))
            ->call('submit')
            ->assertHasErrors(['data.submission_timezone']);

        expect(Event::query()->where('title', 'Seasonal Divergence Requires Choice')->exists())->toBeFalse();
    } finally {
        Carbon::setTestNow();
    }
})->with([
    'january matching offsets' => '2026-01-15 12:00:00',
    'july differing offsets' => '2026-07-15 12:00:00',
]);

it('collapses equivalent zones for countries without a preferred representative', function () {
    $fixtures = submissionTimezoneFixtures();
    $genericId = (string) ensureTestAddressCountry('XX', 'Equivalent Test', 'XXX', ['Asia/Kuala_Lumpur', 'Asia/Singapore'])->getKey();
    syncPrimaryAddressForTest($fixtures['institution'], ['country_id' => $genericId]);

    $component = Livewire::test(Create::class)
        ->set('data.submission_country_id', $genericId);

    $component
        ->assertSet('data.submission_timezone', 'Asia/Kuala_Lumpur')
        ->assertFormFieldHidden('submission_timezone');

    expect($component->instance()->clientProgressConfiguration()['multi_timezone_country_ids'])
        ->not->toContain($genericId);

    setSubmitEventFormState($component, submissionTimezoneFormData($fixtures, [
        'title' => 'Generic Equivalent Auto Event',
        'submission_country_id' => $genericId,
    ]))
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('submit-event.success'));

    expect(submittedOccurrenceByTitle('Generic Equivalent Auto Event')->timezone)
        ->toBe('Asia/Kuala_Lumpur');
});

it('defaults the collapsed representative for duplicate sources outside the effective options', function () {
    $malaysiaId = (string) ensureTestAddressCountry('MY', 'Malaysia', 'MYS', ['Asia/Kuala_Lumpur', 'Asia/Kuching'], '60')->getKey();

    $sourceEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'published_at' => now(),
        'timezone' => 'Asia/Kuching',
        'starts_at' => now()->addDays(9)->setTimezone('UTC'),
    ]);

    $prefill = SubmitEventPrefill::duplicateDefaults(
        $sourceEvent->fresh(),
        null,
        $malaysiaId,
    );

    expect($prefill['submission_timezone'])->toBe('Asia/Kuala_Lumpur');
});

it('exposes collapsed effective zones through the frontend api contract', function () {
    $malaysiaId = (string) ensureTestAddressCountry('MY', 'Malaysia', 'MYS', ['Asia/Kuala_Lumpur', 'Asia/Kuching'], '60')->getKey();
    $indonesiaId = submissionTimezoneMultiCountry();

    $contract = $this->getJson(route('api.client.forms.submit-event'))
        ->assertOk()
        ->json('data');

    $timezoneField = collect($contract['fields'])->firstWhere('name', 'submission_timezone');
    $rule = collect($contract['conditional_rules'])->firstWhere('field', 'submission_timezone');

    expect($timezoneField['options_by_country'][$malaysiaId] ?? null)->toBe(['Asia/Kuala_Lumpur'])
        ->and($timezoneField['options_by_country'][$indonesiaId] ?? null)->toBe(['Asia/Jakarta', 'Asia/Jayapura'])
        ->and($rule['required_when']['submission_country_id'] ?? [])->toContain($indonesiaId)
        ->and($rule['required_when']['submission_country_id'] ?? [])->not->toContain($malaysiaId);
});

it('clears the timezone choice when the country changes and auto-fills single zones', function () {
    $malaysiaId = (string) ensureTestMalaysiaCountry()->getKey();
    $indonesiaId = submissionTimezoneMultiCountry();
    $singaporeId = (string) ensureTestAddressCountry('SG', 'Singapore', 'SGP', ['Asia/Singapore'], '65')->getKey();
    $americaId = (string) ensureTestAddressCountry('US', 'United States', 'USA', ['America/New_York', 'America/Los_Angeles'], '1')->getKey();

    Livewire::test(Create::class)
        ->assertSet('data.submission_timezone', 'Asia/Kuala_Lumpur')
        ->set('data.submission_country_id', $indonesiaId)
        ->assertSet('data.submission_timezone', null)
        ->set('data.submission_timezone', 'Asia/Jayapura')
        ->assertSet('data.submission_timezone', 'Asia/Jayapura')
        ->set('data.submission_country_id', $americaId)
        ->assertSet('data.submission_timezone', null)
        ->set('data.submission_timezone', 'America/New_York')
        ->set('data.submission_country_id', $singaporeId)
        ->assertSet('data.submission_timezone', 'Asia/Singapore')
        ->set('data.submission_country_id', $malaysiaId)
        ->assertSet('data.submission_timezone', 'Asia/Kuala_Lumpur');
});
