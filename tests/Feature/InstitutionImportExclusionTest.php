<?php

use App\Features\Institutions\Actions\DeleteInstitutionAction;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Models\InstitutionImportExclusion;

it('records source-backed deletions as permanent exclusions', function () {
    $institution = Institution::factory()->create(['status' => InstitutionStatus::Verified->value]);

    Institution::query()->whereKey($institution->getKey())->update([
        'source' => 'masjid-csv',
        'external_ref' => '101',
    ]);

    $institutionId = (string) $institution->getKey();
    $institution->refresh();
    app(DeleteInstitutionAction::class)->handle($institution);

    $exclusion = InstitutionImportExclusion::forIdentity('masjid-csv', '101');
    expect($exclusion)->not()->toBeNull()
        ->and($exclusion->source)->toBe('masjid-csv')
        ->and($exclusion->external_ref)->toBe('101')
        ->and((string) $exclusion->institution_id)->toBe($institutionId)
        ->and($exclusion->deleted_at)->not()->toBeNull();
});

it('ignores deletions of rows without provenance', function () {
    $institution = Institution::factory()->create(['status' => InstitutionStatus::Verified->value]);
    app(DeleteInstitutionAction::class)->handle($institution);

    expect(InstitutionImportExclusion::query()->count())->toBe(0);
});

it('records exclusion identities byte-identically without rewriting', function () {
    $institution = Institution::factory()->create(['status' => InstitutionStatus::Verified->value]);

    Institution::query()->whereKey($institution->getKey())->update([
        'source' => ' padded-source ',
        'external_ref' => ' P1 ',
    ]);

    $institution->refresh()->delete();

    $exclusion = InstitutionImportExclusion::forIdentity(' padded-source ', ' P1 ');
    expect($exclusion)->not()->toBeNull()
        ->and($exclusion->source)->toBe(' padded-source ')
        ->and($exclusion->external_ref)->toBe(' P1 ');
});

it('rolls back institution deletion when recording the import exclusion is vetoed', function (): void {
    $institution = Institution::factory()->create();
    Institution::query()->whereKey($institution->getKey())->update([
        'source' => 'masjid-csv',
        'external_ref' => 'vetoed-exclusion',
    ]);
    $institution->refresh();
    InstitutionImportExclusion::creating(static fn (): bool => false);

    expect(fn () => app(DeleteInstitutionAction::class)->handle($institution))
        ->toThrow(RuntimeException::class, 'Institution import exclusion was not created.')
        ->and(Institution::query()->find($institution->getKey()))->not->toBeNull()
        ->and(InstitutionImportExclusion::forIdentity('masjid-csv', 'vetoed-exclusion'))->toBeNull();
});
