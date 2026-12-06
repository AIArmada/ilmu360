<?php

use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Events\Actions\Authoring\EnsureEventTaxonomyTermAction;
use App\Features\Events\Api\EventTaxonomyCode;

it('delegates contribution taxonomy term creation without changing the host vocabulary', function (): void {
    $action = app(EnsureEventTaxonomyTermAction::class);
    $type = EventTaxonomyCode::Domain;
    $id = $action->handle($type->value, 'Wave Five Example');

    expect($action->handle($type->value, 'wave five example'))->toBe($id)
        ->and($action->handle($type->value, '  '))->toBeEmpty();

    $term = EventTerm::query()->findOrFail($id);

    expect($term->taxonomy->code)->toBe($type->value)
        ->and($term->name)->toBe('Wave Five Example')
        ->and($term->is_active)->toBeTrue()
        ->and(fn () => $action->handle('unsupported-test-taxonomy', 'Example'))->toThrow(InvalidArgumentException::class);
});
