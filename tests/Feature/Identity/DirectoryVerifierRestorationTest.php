<?php

use AIArmada\References\Actions\TransitionReferenceStatus;
use AIArmada\References\Enums\ReferenceStatus;
use App\Features\DonationChannels\Actions\RestoreDonationChannelVerifierAction;
use App\Features\DonationChannels\Models\DonationChannel;
use App\Features\Institutions\Actions\RestoreInstitutionVerifierAction;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Actions\RestorePersonVerifierAction;
use App\Features\Persons\Models\Person;
use App\Features\Places\Actions\Venues\RestoreVenueVerifierAction;
use App\Features\Places\Models\Venue;
use App\Features\References\Actions\RestoreReferenceVerifierAction;
use App\Features\References\Models\Reference;
use App\Models\User;

it('restores directory verifier IDs without accepting malformed IDs or replacing existing verifiers', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $institution = Institution::factory()->create(['verified_by' => null]);
    $person = Person::factory()->create(['verified_by' => null]);
    $venue = Venue::factory()->create(['verified_by' => null]);
    $reference = Reference::factory()->create(['verified_by' => null]);
    $reassigned = Person::factory()->create(['verified_by' => $other->id]);
    $unselected = Person::factory()->create(['verified_by' => null]);

    app(RestoreInstitutionVerifierAction::class)->handle((string) $user->id, [(string) $institution->id, 'invalid']);
    app(RestorePersonVerifierAction::class)->handle((string) $user->id, [(string) $person->id, (string) $reassigned->id, (string) $person->id, 'invalid']);
    app(RestoreVenueVerifierAction::class)->handle((string) $user->id, [(string) $venue->id, 'invalid']);
    app(RestoreReferenceVerifierAction::class)->handle((string) $user->id, [(string) $reference->id, 'invalid']);

    expect($institution->refresh()->verified_by)->toBe($user->id)
        ->and($person->refresh()->verified_by)->toBe($user->id)
        ->and($venue->refresh()->verified_by)->toBe($user->id)
        ->and($reference->refresh()->verified_by)->toBe($user->id)
        ->and($reassigned->refresh()->verified_by)->toBe($other->id)
        ->and($unselected->refresh()->verified_by)->toBeNull();
});

it('restores donation channel verifier IDs across batches without changing unrelated or reassigned rows', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $institution = Institution::factory()->create();
    $attributes = [
        'donatable_type' => $institution->getMorphClass(),
        'donatable_id' => $institution->id,
        'verified_by' => null,
    ];
    $channels = DonationChannel::factory()->bankAccount()->count(501)->createQuietly($attributes);
    $unselected = DonationChannel::factory()->bankAccount()->createQuietly($attributes);
    $reassigned = DonationChannel::factory()->bankAccount()->createQuietly(array_replace($attributes, ['verified_by' => $other->id]));
    $ids = $channels->map(static fn (DonationChannel $channel): string => (string) $channel->getKey())->all();

    app(RestoreDonationChannelVerifierAction::class)->handle((string) $user->id, [...$ids, $ids[0], (string) $reassigned->id, 'invalid']);

    expect(DonationChannel::query()->whereKey($ids)->where('verified_by', $user->id)->count())->toBe(501)
        ->and($unselected->refresh()->verified_by)->toBeNull()
        ->and($reassigned->refresh()->verified_by)->toBe($other->id);
});

it('ignores malformed verifier account identifiers for directory lifecycle operations', function (string $model, string $detach, string $restore): void {
    $user = User::factory()->create();
    $assigned = $model::factory()->create(['verified_by' => $user->getKey()]);
    $unassigned = $model::factory()->create(['verified_by' => null]);

    app($detach)->handle('invalid-account');
    app($restore)->handle('invalid-account', [(string) $unassigned->getKey()]);

    expect($assigned->refresh()->verified_by)->toBe($user->getKey())
        ->and($unassigned->refresh()->verified_by)->toBeNull();
})->with([
    [Institution::class, App\Features\Institutions\Actions\DetachInstitutionVerifierAction::class, RestoreInstitutionVerifierAction::class],
    [Person::class, App\Features\Persons\Actions\DetachPersonVerifierAction::class, RestorePersonVerifierAction::class],
    [Reference::class, App\Features\References\Actions\DetachReferenceVerifierAction::class, RestoreReferenceVerifierAction::class],
    [Venue::class, App\Features\Places\Actions\Venues\DetachVenueVerifierAction::class, RestoreVenueVerifierAction::class],
]);

it('preserves lifecycle timestamps when a directory status transition is replayed', function (string $model, string $action): void {
    $record = $model::factory()->create(['status' => 'pending']);
    $id = (string) $record->getKey();

    if ($record instanceof Reference) {
        app(TransitionReferenceStatus::class)->handle($record, ReferenceStatus::Verified);
    } else {
        app($action)->handle($id, 'verified');
    }
    $record->refresh();
    $verifiedAt = $record->getRawOriginal('verified_at');
    $changedAt = $record->getRawOriginal('last_state_change_at');

    expect($verifiedAt)->not->toBeNull()
        ->and($changedAt)->not->toBeNull();

    $this->travel(1)->minutes();

    if ($record instanceof Reference) {
        app(TransitionReferenceStatus::class)->handle($record, ReferenceStatus::Verified);
    } else {
        app($action)->handle($id, 'verified');
    }
    $record->refresh();

    expect($record->getRawOriginal('verified_at'))->toBe($verifiedAt)
        ->and($record->getRawOriginal('last_state_change_at'))->toBe($changedAt);
})->with([
    [Institution::class, App\Features\Institutions\Actions\ChangeInstitutionStatusAction::class],
    [Person::class, App\Features\Persons\Actions\ChangePersonStatusAction::class],
    [Reference::class, TransitionReferenceStatus::class],
    [Venue::class, App\Features\Places\Actions\Venues\ChangeVenueStatusAction::class],
]);
