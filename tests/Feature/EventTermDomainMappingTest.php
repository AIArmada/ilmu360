<?php

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use AIArmada\FilamentEvents\Resources\EventTermResource\Pages\CreateEventTerm;
use AIArmada\FilamentEvents\Resources\EventTermResource\Pages\EditEventTerm;
use App\Features\Events\Actions\Authoring\SyncEventTermDomainMappingAction;
use App\Features\Events\Api\EventTaxonomyCode;
use App\Features\Events\Services\SubmitEventOptionsProvider;
use App\Models\User;
use Livewire\Livewire;

function termMappingAdminUser(): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate('admin', 'web'));

    return $user;
}

it('shows domain mapping for discipline and issue terms', function () {
    $this->actingAs(termMappingAdminUser());

    $disciplineTaxonomyId = (string) submitEventTerm('discipline')->event_taxonomy_id;
    $issueTaxonomyId = (string) submitEventTerm('issue')->event_taxonomy_id;
    $domainTaxonomyId = (string) submitEventTerm('domain')->event_taxonomy_id;

    Livewire::test(CreateEventTerm::class)
        ->fillForm(['event_taxonomy_id' => $disciplineTaxonomyId])
        ->assertFormFieldVisible('domain_ids')
        ->fillForm(['event_taxonomy_id' => $issueTaxonomyId])
        ->assertFormFieldVisible('domain_ids')
        ->fillForm(['event_taxonomy_id' => $domainTaxonomyId])
        ->assertFormFieldHidden('domain_ids');
});

it('creates a discipline term with domain mapping', function () {
    $this->actingAs(termMappingAdminUser());

    $agamaId = (string) submitEventTerm('domain')->id;
    $disciplineTaxonomyId = (string) submitEventTerm('discipline')->event_taxonomy_id;

    Livewire::test(CreateEventTerm::class)
        ->fillForm([
            'event_taxonomy_id' => $disciplineTaxonomyId,
            'code' => 'test-discipline-mapping',
            'name' => 'Test Discipline Mapping',
            'domain_ids' => [$agamaId],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(EventTerm::query()->where('code', 'test-discipline-mapping')->firstOrFail()->metadata)
        ->toBe(['domain_ids' => [$agamaId]]);
});

it('hydrates existing domain mapping on the edit form', function () {
    $this->actingAs(termMappingAdminUser());

    $agamaId = (string) submitEventTerm('domain')->id;
    $term = submitEventTerm('discipline');
    app(SyncEventTermDomainMappingAction::class)->handle($term, [$agamaId]);

    Livewire::test(EditEventTerm::class, ['record' => $term->getKey()])
        ->assertFormFieldVisible('domain_ids')
        ->assertSet('data.domain_ids', [$agamaId]);
});

it('persists domain mapping into term metadata', function () {
    $agama = submitEventTerm('domain');
    $pendidikan = submitEventTerm('domain');
    $term = submitEventTerm('discipline');

    app(SyncEventTermDomainMappingAction::class)->handle($term, [(string) $agama->id, (string) $pendidikan->id]);

    expect($term->fresh()->metadata)->toBe(['domain_ids' => [(string) $agama->id, (string) $pendidikan->id]]);
});

it('clears the mapping key when no domains are selected', function () {
    $term = submitEventTerm('discipline');
    $term->metadata = ['domain_ids' => ['some-id'], 'other' => 'kept'];
    $term->save();

    app(SyncEventTermDomainMappingAction::class)->handle($term, []);

    expect($term->fresh()->metadata)->toBe(['other' => 'kept']);
});

it('stores null metadata when clearing the only mapping key', function () {
    $term = submitEventTerm('discipline');
    $term->metadata = ['domain_ids' => ['some-id']];
    $term->save();

    app(SyncEventTermDomainMappingAction::class)->handle($term, []);

    expect($term->fresh()->metadata)->toBeNull();
});

it('filters discipline options by the selected domain', function () {
    $agama = submitEventTerm('domain');
    $pendidikan = submitEventTerm('domain');

    $agamaOnly = submitEventTerm('discipline');
    app(SyncEventTermDomainMappingAction::class)->handle($agamaOnly, [(string) $agama->id]);

    $global = submitEventTerm('discipline');

    $pendidikanOnly = submitEventTerm('discipline');
    app(SyncEventTermDomainMappingAction::class)->handle($pendidikanOnly, [(string) $pendidikan->id]);

    $options = app(SubmitEventOptionsProvider::class)->taxonomyTermOptionsForDomains(EventTaxonomyCode::Discipline, [(string) $agama->id]);

    expect($options)
        ->toHaveKey((string) $agamaOnly->id)
        ->toHaveKey((string) $global->id)
        ->not->toHaveKey((string) $pendidikanOnly->id);

    $options = app(SubmitEventOptionsProvider::class)->taxonomyTermOptionsForDomains(EventTaxonomyCode::Discipline, [(string) $pendidikan->id]);

    expect($options)
        ->toHaveKey((string) $pendidikanOnly->id)
        ->toHaveKey((string) $global->id)
        ->not->toHaveKey((string) $agamaOnly->id);

    $options = app(SubmitEventOptionsProvider::class)->taxonomyTermOptionsForDomains(EventTaxonomyCode::Discipline, [
        (string) $agama->id,
        (string) $pendidikan->id,
    ]);

    expect($options)->toHaveKeys([(string) $agamaOnly->id, (string) $pendidikanOnly->id, (string) $global->id]);
});

it('filters issue options by the selected domain', function () {
    $agama = submitEventTerm('domain');
    $pendidikan = submitEventTerm('domain');

    $agamaOnly = submitEventTerm('issue');
    app(SyncEventTermDomainMappingAction::class)->handle($agamaOnly, [(string) $agama->id]);

    $global = submitEventTerm('issue');

    $pendidikanOnly = submitEventTerm('issue');
    app(SyncEventTermDomainMappingAction::class)->handle($pendidikanOnly, [(string) $pendidikan->id]);

    $options = app(SubmitEventOptionsProvider::class)->taxonomyTermOptionsForDomains(EventTaxonomyCode::Issue, [(string) $agama->id]);

    expect($options)
        ->toHaveKey((string) $agamaOnly->id)
        ->toHaveKey((string) $global->id)
        ->not->toHaveKey((string) $pendidikanOnly->id);

    $options = app(SubmitEventOptionsProvider::class)->taxonomyTermOptionsForDomains(EventTaxonomyCode::Issue, [(string) $pendidikan->id]);

    expect($options)
        ->toHaveKey((string) $pendidikanOnly->id)
        ->toHaveKey((string) $global->id)
        ->not->toHaveKey((string) $agamaOnly->id);
});

it('rejects malformed or non-domain mapping values without clearing current metadata', function (): void {
    $domain = submitEventTerm('domain');
    $discipline = submitEventTerm('discipline');
    $action = app(SyncEventTermDomainMappingAction::class);
    $action->handle($discipline, [(string) $domain->getKey()]);
    $original = $discipline->fresh()->metadata;

    foreach (['invalid', ['invalid'], [[(string) $domain->getKey()]], ['key' => (string) $domain->getKey()], [(string) $discipline->getKey()], [(string) str()->uuid()]] as $invalid) {
        expect(fn () => $action->handle($discipline, $invalid))->toThrow(\Illuminate\Validation\ValidationException::class)
            ->and($discipline->fresh()->metadata)->toBe($original);
    }
});

it('preserves metadata changed after the domain mapping record was loaded', function (): void {
    $domain = submitEventTerm('domain');
    $term = submitEventTerm('discipline');
    $stale = $term->fresh();
    $term->update(['metadata' => ['other' => 'concurrent update']]);

    app(SyncEventTermDomainMappingAction::class)->handle($stale, [(string) $domain->getKey(), (string) $domain->getKey()]);

    expect($term->fresh()->metadata)->toBe(['other' => 'concurrent update', 'domain_ids' => [(string) $domain->getKey()]]);
});
