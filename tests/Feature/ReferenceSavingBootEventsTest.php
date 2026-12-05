<?php

use AIArmada\References\Enums\ReferenceStatus;
use App\Features\References\Api\Enums\ReferenceType;
use App\Features\References\Api\ReferenceWorkflow;
use App\Features\References\Models\Reference;
use App\Models\User;
use Illuminate\Validation\ValidationException;

it('auto-generates a slug when slug is blank on save', function () {
    $reference = Reference::factory()->create([
        'slug' => '',
        'title' => 'Kitab Al-Hikam',
    ]);

    expect($reference->slug)->not->toBeEmpty()
        ->and($reference->slug)->toContain('kitab-al-hikam');
});

it('keeps existing slug when slug is already set', function () {
    $reference = Reference::factory()->create([
        'slug' => 'my-custom-slug',
        'title' => 'Kitab Al-Hikam',
    ]);

    expect($reference->slug)->toBe('my-custom-slug');
});

it('sets verified_by to the authenticated user when status changes to verified', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $reference = Reference::factory()->pending()->create([
        'status' => 'pending',
    ]);

    expect($reference->verified_by)->toBeNull();

    $reference->update(['status' => 'verified']);

    expect($reference->fresh()->verified_by)->toBe((string) $user->getKey());
});

it('sets published_at when an existing unpublished reference becomes pending', function () {
    $reference = Reference::factory()->unpublished()->create([
        'status' => 'inactive',
    ]);

    expect($reference->published_at)->toBeNull();

    $reference->update(['status' => 'pending']);

    expect($reference->fresh()->published_at)->not->toBeNull();
});

it('keeps an explicitly unpublished new reference unpublished', function () {
    $reference = Reference::factory()->unpublished()->create([
        'status' => 'pending',
    ]);

    expect($reference->published_at)->toBeNull();
});

it('does not set verified_by when status is not verified', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $reference = Reference::factory()->create([
        'status' => 'pending',
        'verified_by' => null,
    ]);

    expect($reference->verified_by)->toBeNull();
});

it('normalizes part fields for book references with a parent', function () {
    $parent = Reference::factory()->create([
        'type' => ReferenceType::Book->value,
    ]);

    $reference = Reference::factory()->create([
        'type' => ReferenceType::Book->value,
        'record_kind' => 'part',
        'parent_id' => $parent->id,
        'part_type' => 'jilid',
        'part_number' => '2',
        'part_label' => null,
    ]);

    expect($reference->parent_id)->toBe((string) $parent->getKey())
        ->and($reference->partTypeValue())->toBe('jilid')
        ->and($reference->partNumberValue())->toBe('2')
        ->and($reference->fresh()->partTypeValue())->toBe('jilid')
        ->and($reference->fresh()->partNumberValue())->toBe('2');
});

it('rejects editions and parts for non-book references', function () {
    $parent = Reference::factory()->create(['type' => ReferenceType::Book->value]);

    expect(fn () => Reference::factory()->create([
        'type' => ReferenceType::Article->value,
        'record_kind' => 'part',
        'parent_id' => $parent->id,
        'part_type' => 'jilid',
        'part_number' => '2',
    ]))->toThrow(ValidationException::class);
});

it('clears part fields when parent_id is blank for book references', function () {
    $reference = Reference::factory()->create([
        'type' => ReferenceType::Book->value,
        'parent_id' => null,
        'part_type' => 'jilid',
        'part_number' => 2,
    ]);

    expect($reference->parent_id)->toBeNull()
        ->and($reference->partTypeValue())->toBeNull()
        ->and($reference->partNumberValue())->toBeNull()
        ->and($reference->reference_parts)->toBeNull();
});

it('validates host lifecycle status even when model events are suppressed', function () {
    $reference = Reference::factory()->unpublished()->create(['status' => 'inactive']);

    $reference->status = ReferenceStatus::Pending;

    expect($reference->saveQuietly())->toBeTrue()
        ->and($reference->fresh()->published_at)->not->toBeNull()
        ->and(fn () => $reference->status = 'unknown')->toThrow(ValueError::class);
});

it('retains label-only host reference parts in the canonical grouped projection', function (): void {
    $parent = Reference::factory()->create(['type' => ReferenceType::Book->value]);

    $reference = Reference::factory()->create([
        'type' => ReferenceType::Book->value,
        'record_kind' => 'part',
        'parent_id' => $parent->id,
        'part_type' => 'jilid',
        'part_number' => null,
        'part_label' => 'Muqaddimah',
    ])->fresh();

    expect($reference->partNumberValue())->toBeNull()
        ->and($reference->partLabelValue())->toBe('Muqaddimah')
        ->and($reference->getPartsGrouped()[0]['value'])->toBe('Muqaddimah');
});

it('rejects vetoed reference mutations without changing persisted state', function (string $operation): void {
    $reference = Reference::factory()->pending()->create();
    $original = $reference->fresh()->getAttributes();

    if ($operation === 'delete') {
        Reference::deleting(static fn (): bool => false);
    } else {
        Reference::saving(static fn (): bool => false);
    }

    expect(fn () => match ($operation) {
        'status' => app(ReferenceWorkflow::class)->changeStatus((string) $reference->getKey(), ReferenceStatus::Verified),
        'contribution' => app(App\Features\References\Actions\ApplyReferenceContributionAction::class)->handle($reference, ['title' => 'Vetoed title']),
        'delete' => app(App\Features\References\Actions\DeleteReferenceAction::class)->handle($reference),
    })->toThrow(RuntimeException::class, $operation === 'status' ? 'Reference status transition was cancelled.' : 'vetoed')
        ->and($reference->fresh()->getAttributes())->toBe($original);
})->with(['status', 'contribution', 'delete']);
