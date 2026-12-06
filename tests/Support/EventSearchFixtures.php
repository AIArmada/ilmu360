<?php

use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Events\Features\Taxonomy\Models\EventClassification;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Events\Api\Enums\EventFormat;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use Illuminate\Support\Str;

function createVisibleEventForSearch(array $attributes = []): Event
{
    return Event::factory()->create(array_merge([
        'institution_id' => Institution::factory(),
        'default_venue_id' => null,
        'delivery_mode' => EventFormat::Physical,
    ], $attributes));
}

function eventsIndexUrl(array|string|null $query = null): string
{
    if (is_array($query)) {
        return route('events.index', $query, false);
    }

    $url = route('events.index', [], false);

    if ($query === null) {
        return $url;
    }

    $query = ltrim($query, '?');

    if ($query === '') {
        return $url;
    }

    return $url.'?'.$query;
}

function eventShowUrl(Event $event): string
{
    return route('events.show', ['event' => $event->slug], false);
}

function eventRegistrationUrl(Event $event): string
{
    return route('api.events.registrations.store', ['event' => $event->slug], false);
}

function ensureAddressCountryForTests(
    string $iso2 = 'MY',
    string $name = 'Malaysia',
    string $iso3 = 'MYS',
    array $timezones = ['Asia/Kuala_Lumpur'],
    string $phoneCode = '60',
): AddressCountry {
    return AddressCountry::query()->firstOrCreate(
        ['iso2' => $iso2],
        [
            'name' => $name,
            'iso3' => $iso3,
            'phone_code' => $phoneCode,
            'region' => 'Asia',
            'subregion' => 'South-Eastern Asia',
        ],
    );
}

function ensureMalaysiaCountryForTests(): AddressCountry
{
    return ensureAddressCountryForTests();
}

function createAddressAreaForTests(
    string $name,
    int $level,
    ?AddressArea $parent = null,
    ?AddressCountry $country = null,
    ?string $type = null,
): AddressArea {
    $country ??= ensureMalaysiaCountryForTests();
    $type ??= match ($level) {
        1 => 'state',
        2 => 'district',
        3 => 'subdistrict',
        default => 'area',
    };

    return AddressArea::query()->create([
        'country_id' => $country->id,
        'parent_id' => $parent?->id,
        'country_code' => $country->iso2,
        'type' => $type,
        'level' => $level,
        'name' => $name,
        'slug' => Str::slug($name),
        'source' => 'tests',
        'source_id' => strtolower($country->iso2).'-'.$type.'-'.Str::slug($name).'-'.Str::lower(Str::random(6)),
        'parent_source_id' => $parent?->source_id,
    ]);
}

function ensureMalaysiaStateForTests(string $name = 'Selangor'): AddressArea
{
    $country = ensureMalaysiaCountryForTests();

    /** @var AddressArea $state */
    $state = AddressArea::query()->firstOrCreate(
        [
            'country_id' => $country->id,
            'level' => 1,
            'name' => $name,
        ],
        [
            'parent_id' => null,
            'country_code' => $country->iso2,
            'type' => 'state',
            'slug' => Str::slug($name),
            'source' => 'tests',
            'source_id' => 'my-state-'.Str::slug($name),
        ],
    );

    return $state;
}

function updatePrimaryAddressForSearch(mixed $model, array $attributes): void
{
    syncPrimaryAddressForTest($model, $attributes);
}

function hiddenAttributeRegexForTestId(string $testId): string
{
    return '/data-testid="'.preg_quote($testId, '/').'"[^>]*\shidden(?:=|(?=[\s>]))/';
}

function attachTermToEventForTest(Event $event, EventTerm $term): void
{
    EventClassification::query()->create([
        'event_id' => $event->id,
        'event_taxonomy_id' => $term->event_taxonomy_id,
        'event_term_id' => $term->id,
        'taxonomy_code' => EventTaxonomy::query()->findOrFail($term->event_taxonomy_id)->code,
        'term_code' => $term->code,
    ]);
}
