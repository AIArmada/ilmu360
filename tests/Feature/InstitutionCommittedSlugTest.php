<?php

use App\Features\Institutions\Actions\SaveInstitutionAction;
use App\Features\Institutions\Models\Institution;
use App\Models\User;
use Illuminate\Support\Facades\DB;

it('keeps an explicit slug consistent under a real outer transaction', function () {
    $actor = User::factory()->create();
    $institution = Institution::factory()->create([
        'name' => 'Masjid Outer Slug',
        'slug' => 'masjid-outer-slug',
    ]);

    $result = DB::transaction(fn () => SaveInstitutionAction::run([
        'name' => 'Masjid Outer Renamed',
        'type' => 'masjid',
        'slug' => 'masjid-outer-explicit',
    ], $actor, $institution));

    expect($result)->toBeInstanceOf(Institution::class)
        ->and($result->slug)->toBe('masjid-outer-explicit')
        ->and($institution->fresh()?->slug)->toBe('masjid-outer-explicit');
});
