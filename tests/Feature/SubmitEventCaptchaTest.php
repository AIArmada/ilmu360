<?php

use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventFormat;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\EntryPoints\Livewire\Pages\SubmitEvent\Create;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Platform\Captcha\TurnstileVerifier;
use App\Shared\Captcha\CaptchaVerifier;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/**
 * @return array{domain_tag: EventTerm, discipline_tag: EventTerm, institution: Institution, person: Person}
 */
function submitEventCaptchaFixtures(): array
{
    return [
        'domain_tag' => EventTerm::factory()->create([
            'event_taxonomy_id' => EventTaxonomy::factory()->create(['code' => 'domain', 'is_active' => true])->id,
            'is_active' => true,
        ]),
        'discipline_tag' => EventTerm::factory()->create([
            'event_taxonomy_id' => EventTaxonomy::factory()->create(['code' => 'discipline', 'is_active' => true])->id,
            'is_active' => true,
        ]),
        'institution' => Institution::factory()->create(['status' => 'verified']),
        'person' => Person::factory()->create(['status' => 'verified']),
    ];
}

/**
 * @param  array{domain_tag: EventTerm, discipline_tag: EventTerm, institution: Institution, person: Person}  $fixtures
 */
function fillSubmitEventCaptchaForm(mixed $component, array $fixtures, string $title): void
{
    setSubmitEventFormState($component, [
        'title' => $title,
        'domain_tags' => [$fixtures['domain_tag']->id],
        'discipline_tags' => [$fixtures['discipline_tag']->id],
        'event_category_ids' => eventCategoryId('kuliah_ceramah'),
        'event_date' => now()->addDays(5)->toDateString(),
        'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
        'description' => 'Test description',
        'event_format' => EventFormat::Physical->value,
        'visibility' => EventVisibility::Public->value,
        'gender' => EventGenderRestriction::All->value,
        'age_group' => [EventAgeGroup::AllAges->value],
        'languages' => [languageId('ms')],
        'primary_organizer_id' => $fixtures['institution']->id,
        'persons' => [$fixtures['person']->id],
        'submitter_name' => 'Test User',
        'submitter_email' => 'test@example.com',
    ]);
}

it('rejects submission when turnstile verification fails', function () {
    $this->seed(EventRoleSeeder::class);

    config([
        'services.turnstile.enabled' => true,
        'services.turnstile.site_key' => 'test-site-key',
        'services.turnstile.secret_key' => 'test-secret-key',
        'services.turnstile.expected_action' => 'submit_event',
        'services.turnstile.hostnames' => ['ilmu360.test'],
    ]);

    Http::fake([
        'api.aladhan.com/*' => Http::response([
            'code' => 200,
            'status' => 'OK',
            'data' => [
                'timings' => [
                    'Fajr' => '05:50',
                    'Dhuhr' => '13:15',
                    'Asr' => '16:40',
                    'Maghrib' => '19:25',
                    'Isha' => '20:35',
                ],
            ],
        ], 200),
        'challenges.cloudflare.com/*' => Http::response(['success' => false], 200),
    ]);

    $fixtures = submitEventCaptchaFixtures();

    $component = Livewire::test(Create::class);
    fillSubmitEventCaptchaForm($component, $fixtures, 'Event Captcha Failed');

    $component
        ->set('data.captcha_token', 'invalid-token')
        ->call('submit')
        ->assertDispatched('turnstile-reset')
        ->assertHasErrors(['data.captcha_token']);

    expect(Event::where('title', 'Event Captcha Failed')->exists())->toBeFalse();
});

it('accepts submission when turnstile verification succeeds', function () {
    $this->seed(EventRoleSeeder::class);

    config([
        'services.turnstile.enabled' => true,
        'services.turnstile.site_key' => 'test-site-key',
        'services.turnstile.secret_key' => 'test-secret-key',
        'services.turnstile.expected_action' => 'submit_event',
        'services.turnstile.hostnames' => ['ilmu360.test'],
    ]);

    Http::fake([
        'api.aladhan.com/*' => Http::response([
            'code' => 200,
            'status' => 'OK',
            'data' => [
                'timings' => [
                    'Fajr' => '05:50',
                    'Dhuhr' => '13:15',
                    'Asr' => '16:40',
                    'Maghrib' => '19:25',
                    'Isha' => '20:35',
                ],
            ],
        ], 200),
        'challenges.cloudflare.com/*' => Http::response([
            'success' => true,
            'action' => 'submit_event',
            'hostname' => 'ilmu360.test',
        ], 200),
    ]);

    $fixtures = submitEventCaptchaFixtures();

    $component = Livewire::test(Create::class);
    fillSubmitEventCaptchaForm($component, $fixtures, 'Event Captcha Passed');

    $component
        ->set('data.captcha_token', 'valid-token')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('submit-event.success'));

    expect(EventOccurrence::query()->where('title', 'Event Captcha Passed')->exists())->toBeTrue();

    Http::assertSentCount(1);
});

it('fails closed when turnstile is enabled without both credentials', function (): void {
    Http::fake();

    config([
        'services.turnstile.enabled' => true,
        'services.turnstile.site_key' => null,
        'services.turnstile.secret_key' => 'test-secret-key',
    ]);

    $verifier = app(CaptchaVerifier::class);

    expect($verifier)->toBeInstanceOf(TurnstileVerifier::class)
        ->and($verifier->verify('token'))->toBeFalse();

    config([
        'services.turnstile.site_key' => 'test-site-key',
        'services.turnstile.secret_key' => ' ',
    ]);

    expect(app(CaptchaVerifier::class)->verify('token'))->toBeFalse();

    config(['services.turnstile.enabled' => false]);

    expect(app(CaptchaVerifier::class)->verify(null))->toBeTrue();

    Http::assertNothingSent();
});
