<?php

use App\Features\Institutions\Actions\ChangeInstitutionStatusAction;
use App\Features\Institutions\Actions\VerifyPendingInstitutionsAction;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Actions\ChangePersonStatusAction;
use App\Features\Persons\Actions\VerifyPendingPersonsAction;
use App\Features\Persons\Models\Person;

it('rejects a vetoed directory lifecycle transition', function (string $model, string $action): void {
    $record = $model::factory()->create(['status' => 'pending']);
    $model::saving(static fn (): bool => false);

    expect(fn () => app($action)->handle((string) $record->getKey(), 'verified'))
        ->toThrow(RuntimeException::class, 'not saved')
        ->and($record->refresh()->getRawOriginal('status'))->toBe('pending');
})->with([
    'institution' => [Institution::class, ChangeInstitutionStatusAction::class],
    'person' => [Person::class, ChangePersonStatusAction::class],
]);

it('rolls back the verification batch if a later record is vetoed', function (string $model, string $action): void {
    $records = $model::factory()->count(2)->create(['status' => 'pending'])->sortBy('id')->values();
    $vetoed = $records->last();
    $model::saving(static fn ($candidate): ?bool => $candidate->is($vetoed) ? false : null);

    expect(fn () => app($action)->handle($records->modelKeys()))
        ->toThrow(RuntimeException::class, 'not saved');

    foreach ($records as $record) {
        expect($record->refresh()->getRawOriginal('status'))->toBe('pending');
    }
})->with([
    'institutions' => [Institution::class, VerifyPendingInstitutionsAction::class],
    'persons' => [Person::class, VerifyPendingPersonsAction::class],
]);

it('rejects a vetoed directory deletion', function (string $model, string $action): void {
    $record = $model::factory()->create();
    $model::deleting(static fn (): bool => false);

    expect(fn () => app($action)->handle($record))
        ->toThrow(RuntimeException::class, 'deletion was vetoed')
        ->and($record->fresh())->not->toBeNull();
})->with([
    'institution' => [Institution::class, App\Features\Institutions\Actions\DeleteInstitutionAction::class],
    'venue' => [App\Features\Places\Models\Venue::class, App\Features\Places\Actions\Venues\DeleteVenueAction::class],
]);

it('rejects invalid venue statuses at the write boundaries', function (): void {
    $venue = App\Features\Places\Models\Venue::factory()->create(['status' => 'pending']);

    expect(fn () => app(App\Features\Places\Actions\Venues\ChangeVenueStatusAction::class)->handle((string) $venue->getKey(), 'invalid'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(App\Features\Places\Actions\Venues\SaveVenueAction::class)->handle(['status' => 'invalid'], $venue))
        ->toThrow(InvalidArgumentException::class)
        ->and($venue->refresh()->getRawOriginal('status'))->toBe('pending');
});

it('continues pruning after an individual deletion veto', function (string $model, string $action): void {
    $records = $model::factory()->count(2)->create([
        'status' => 'pending',
        'created_at' => now()->subDays(2),
    ])->sortBy('id')->values();
    $vetoed = $records->first();
    $prunable = $records->last();
    $model::deleting(static fn ($candidate): ?bool => $candidate->is($vetoed) ? false : null);

    expect(app($action)(24))->toBe(['found' => 2, 'pruned' => 1])
        ->and($model::query()->whereKey($vetoed->getKey())->exists())->toBeTrue()
        ->and($model::query()->whereKey($prunable->getKey())->exists())->toBeFalse();
})->with([
    'institution' => [Institution::class, App\Features\Institutions\Actions\PruneOrphanedInstitutionsAction::class],
    'venue' => [App\Features\Places\Models\Venue::class, App\Features\Places\Actions\PruneOrphanedVenuesAction::class],
]);
