<?php

use AIArmada\Contacting\Enums\SocialPlatform;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use AIArmada\Events\Data\EventFormat;
use App\Features\Events\Api\EventTaxonomyCode;
use App\Features\Prayer\Api\EventPrayerTime;
use AIArmada\References\Enums\ReferenceType;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\AIArmada\EventTaxonomySeeder;
use Illuminate\Support\Facades\App;

beforeEach(function () {
    $this->seed(EventRoleSeeder::class);
});

it('returns translated labels for submit-event enums', function () {
    App::setLocale('en');
    app(EventTaxonomySeeder::class)->run();

    expect(\App\Features\Events\Api\EventFormatPresenter::label(EventFormat::InPerson))->toBe('Physical')
        ->and(EventPrayerTime::SelepasSubuh->getLabel())->toBe('After Fajr')
        ->and(EventTerm::query()->where('code', 'kuliah_ceramah')->value('name'))->toBe('Kuliah / Ceramah')
        ->and(EventTerm::query()->where('code', 'kelas_kursus')->value('name'))->toBe('Kursus / Kelas')
        ->and(\App\Features\References\Api\ReferenceTypePresenter::label(ReferenceType::Book))->toBe('Book')
        ->and(SocialPlatform::X->label())->toBe('X / Twitter')
        ->and(SocialPlatform::Telegram->label())->toBe('Telegram')
        ->and(EventTaxonomyCode::Discipline->label())->toBe('Discipline');
});

it('contains pakistan and bangladesh keys in all locale files', function () {
    foreach (['en', 'ms', 'ms_MY', 'ar', 'jv', 'ta', 'zh', 'id'] as $locale) {
        $translations = json_decode(file_get_contents(base_path("resources/lang/{$locale}.json")), true);

        expect($translations)->toBeArray()
            ->and($translations)->toHaveKey('Pakistan')
            ->and($translations)->toHaveKey('Bangladesh');
    }
});
