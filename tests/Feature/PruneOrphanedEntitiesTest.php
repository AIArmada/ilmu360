<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Institutions\Actions\PruneOrphanedInstitutionsAction;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Persons\Actions\PruneOrphanedPersonsAction;
use App\Features\Persons\Models\Person;
use App\Features\Places\Actions\PruneOrphanedVenuesAction;
use App\Features\Places\Models\Venue;

it('only prunes old pending unassociated records and retains contribution subjects', function (string $model, string $action, string $subjectType): void {
    OwnerContext::withOwner(null, function () use ($model, $action, $subjectType): void {
        $old = now()->subHours(72);
        $orphan = $model::factory()->create(['status' => 'pending', 'created_at' => $old]);
        $protected = $model::factory()->create(['status' => 'pending', 'created_at' => $old]);
        $applicationSubject = $model::factory()->create(['status' => 'pending', 'created_at' => $old]);
        $recent = $model::factory()->create(['status' => 'pending']);
        $verified = $model::factory()->create(['status' => 'verified', 'created_at' => $old]);

        ContributionRequest::factory()->create([
            'subject_type' => $subjectType,
            'entity_type' => $protected->getMorphClass(),
            'entity_id' => $protected->getKey(),
        ]);

        MembershipApplication::factory()->rejected()->create([
            'subject_type' => $subjectType,
            'subject_id' => $applicationSubject->getKey(),
        ]);

        $prune = app($action);

        expect($prune(48, true))->toBe(['found' => 1, 'pruned' => 0])
            ->and($model::query()->whereKey($orphan->getKey())->exists())->toBeTrue()
            ->and($prune(48))->toBe(['found' => 1, 'pruned' => 1])
            ->and($model::query()->whereKey($orphan->getKey())->exists())->toBeFalse()
            ->and($model::query()->whereKey($protected->getKey())->exists())->toBeTrue()
            ->and($model::query()->whereKey($applicationSubject->getKey())->exists())->toBeTrue()
            ->and($model::query()->whereKey($recent->getKey())->exists())->toBeTrue()
            ->and($model::query()->whereKey($verified->getKey())->exists())->toBeTrue()
            ->and($prune(48))->toBe(['found' => 0, 'pruned' => 0]);
    });
})->with([
    'institution' => [Institution::class, PruneOrphanedInstitutionsAction::class, 'institution'],
    'person' => [Person::class, PruneOrphanedPersonsAction::class, 'person'],
]);

it('retains old pending venues with child venues', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $old = now()->subHours(72);
        $orphan = Venue::factory()->create(['status' => 'pending', 'created_at' => $old]);
        $parent = Venue::factory()->create(['status' => 'pending', 'created_at' => $old]);
        $child = Venue::factory()->create(['status' => 'verified', 'parent_venue_id' => $parent->getKey()]);

        $prune = app(PruneOrphanedVenuesAction::class);

        expect($prune(48, true))->toBe(['found' => 1, 'pruned' => 0])
            ->and($prune(48))->toBe(['found' => 1, 'pruned' => 1])
            ->and(Venue::query()->whereKey($orphan->getKey())->exists())->toBeFalse()
            ->and(Venue::query()->whereKey([$parent->getKey(), $child->getKey()])->count())->toBe(2);
    });
});

it('rejects unsafe pruning ages at the action boundary', function (string $action, int $hours): void {
    expect(fn () => app($action)($hours))->toThrow(InvalidArgumentException::class);
})->with([
    PruneOrphanedInstitutionsAction::class,
    PruneOrphanedPersonsAction::class,
    PruneOrphanedVenuesAction::class,
])->with([0, -1]);

it('rejects malformed pruning ages at the console boundary before deleting records', function (string $hours): void {
    $this->artisan('app:prune-orphaned-entities', ['--hours' => $hours])
        ->expectsOutput('The --hours option must be a positive integer.')
        ->assertFailed();
})->with(['0', '-1', 'abc', '1.5']);
