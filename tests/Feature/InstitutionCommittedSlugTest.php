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

it('reports an explicit slug veto after the institution transaction commits', function () {
    $actor = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Masjid Before Commit']);
    $slug = 'masjid-explicit-after-commit';
    $committed = false;

    Institution::saving(static function (Institution $candidate) use (&$committed, $slug): ?bool {
        if ($candidate->slug !== $slug) {
            return null;
        }

        if ($committed) {
            return false;
        }

        DB::afterCommit(static function () use ($candidate, &$committed): void {
            $committed = true;
            Institution::query()->whereKey($candidate->getKey())->update(['slug' => 'masjid-generated-after-commit']);
        });

        return null;
    });

    expect(fn () => SaveInstitutionAction::run([
        'name' => 'Masjid After Commit',
        'type' => 'masjid',
        'slug' => $slug,
    ], $actor, $institution))->toThrow(RuntimeException::class, 'Explicit institution slug save was vetoed after commit.')
        ->and($institution->fresh()?->name)->toBe('Masjid After Commit')
        ->and($institution->fresh()?->slug)->not->toBe($slug);
});
