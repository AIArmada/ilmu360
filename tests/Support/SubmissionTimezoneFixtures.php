<?php

declare(strict_types=1);

use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventFormat;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Prayer\Api\EventPrayerTime;

/**
 * @return array{domain_tag: EventTerm, discipline_tag: EventTerm, institution: Institution, person: Person}
 */
function submissionTimezoneFixtures(): array
{
    return [
        'domain_tag' => submitEventTerm('domain'),
        'discipline_tag' => submitEventTerm('discipline'),
        'institution' => Institution::factory()->create([
            'status' => 'verified',
            'allow_public_event_submission' => true,
        ]),
        'person' => Person::factory()->create([
            'status' => 'verified',
            'allow_public_event_submission' => true,
        ]),
    ];
}

/**
 * @param  array{domain_tag: EventTerm, discipline_tag: EventTerm, institution: Institution, person: Person}  $fixtures
 * @return array<string, mixed>
 */
function submissionTimezoneFormData(array $fixtures, array $overrides = []): array
{
    return array_merge([
        'title' => 'Submission Timezone Event',
        'description' => 'Timezone choice test.',
        'event_date' => now()->addDays(5)->format('Y-m-d'),
        'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
        'event_category_ids' => eventCategoryId('kuliah_ceramah'),
        'event_format' => EventFormat::Physical->value,
        'visibility' => EventVisibility::Public->value,
        'gender' => EventGenderRestriction::All->value,
        'age_group' => [EventAgeGroup::AllAges->value],
        'languages' => [languageId('ms')],
        'domain_tags' => [$fixtures['domain_tag']->id],
        'discipline_tags' => [$fixtures['discipline_tag']->id],
        'primary_organizer_id' => $fixtures['institution']->id,
        'persons' => [$fixtures['person']->id],
        'submitter_name' => 'Guest Submitter',
        'submitter_email' => 'guest@example.com',
        'submission_country_id' => (string) ensureTestMalaysiaCountry()->getKey(),
    ], $overrides);
}

function submissionTimezoneMultiCountry(): string
{
    return (string) ensureTestAddressCountry('ID', 'Indonesia', 'IDN', ['Asia/Jakarta', 'Asia/Jayapura'], '62')->getKey();
}
