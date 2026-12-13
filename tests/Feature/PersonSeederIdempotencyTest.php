<?php

use AIArmada\Contacting\Enums\ContactMethodType;
use App\Features\Persons\Models\Person;
use App\Models\User;
use Database\Seeders\PersonSeeder;
use Illuminate\Support\Facades\DB;

test('person seeder keeps real person contacts idempotent across reruns', function () {
    User::factory()->count(3)->create();

    $this->seed(PersonSeeder::class);

    $person = Person::query()
        ->where('name', 'Fawwaz')
        ->firstOrFail();

    expect($person->contactMethods()->where('type', ContactMethodType::Email->value)->count())->toBe(1)
        ->and($person->contactMethods()->where('type', ContactMethodType::Phone->value)->count())->toBe(1)
        ->and($person->name)->toBe('Fawwaz')
        ->and($person->middle_name)->toBe('Mat')
        ->and($person->family_name)->toBe('Jan')
        ->and($person->formatted_name)->toBe('Ustaz Fawwaz Mat Jan')
        ->and($person->titleAssignments)->toHaveCount(1)
        ->and($person->primaryAddress()?->country_code)->toBe('MY');

    $multiTitlePerson = Person::query()
        ->where('name', 'Muhaya')
        ->firstOrFail();

    expect($multiTitlePerson->family_name)->toBe('Mohamad')
        ->and($multiTitlePerson->formatted_name)->toBe('Prof Dr. Muhaya Mohamad')
        ->and($multiTitlePerson->titleAssignments)->toHaveCount(2)
        ->and($multiTitlePerson->primaryAddress()?->country_code)->toBe('MY');

    $members = DB::table('person_members')->count();
    $this->seed(PersonSeeder::class);

    $person->refresh();

    expect($person->contactMethods()->where('type', ContactMethodType::Email->value)->count())->toBe(1)
        ->and($person->contactMethods()->where('type', ContactMethodType::Phone->value)->count())->toBe(1)
        ->and($person->titleAssignments)->toHaveCount(1)
        ->and(DB::table('person_members')->count())->toBe($members);
});
