<?php

use App\Features\Events\Models\Event;
use AIArmada\CommerceSupport\Features\UserPreferences\Actions\CreateSavedSearch;
use App\Features\References\Models\Reference;
use App\Models\User;

it('filters active references to verified and pending status', function () {
    $verified = Reference::factory()->verified()->create();
    $pending = Reference::factory()->pending()->create();
    $draft = Reference::factory()->create(['status' => 'draft']);

    $active = Reference::active()->get();

    expect($active->pluck('id'))->toContain((string) $verified->getKey())
        ->toContain((string) $pending->getKey())
        ->not->toContain((string) $draft->getKey());
});

it('uses canonical polymorphic report identities without implicit reporter defaults', function (): void {
    $user = User::factory()->create();
    $target = Event::factory()->create();
    $writer = app(\AIArmada\CommerceSupport\Features\Reporting\Actions\CreateReport::class);
    $authenticated = $writer->execute($target, $user, ['report_type' => 'wrong_info']);
    $anonymous = $writer->execute($target, null, ['report_type' => 'wrong_info']);

    expect($authenticated->reporter_type)->toBe($user->getMorphClass())
        ->and($authenticated->reporter_id)->toBe($user->getKey())
        ->and($anonymous->reporter_type)->toBeNull()
        ->and($anonymous->reporter_id)->toBeNull();
});

it('sets the canonical owner identity through the saved search writer', function (): void {
    $user = User::factory()->create();

    $search = app(CreateSavedSearch::class)->execute($user, [
        'name' => 'Canonical search',
    ]);

    expect($search->user_type)->toBe($user->getMorphClass())
        ->and($search->user_id)->toBe((string) $user->getKey());
});

it('does not accept a forged saved search owner identity', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();

    $search = app(CreateSavedSearch::class)->execute($user, [
        'name' => 'Protected search',
        'user_type' => 'custom_type',
        'user_id' => $other->getKey(),
    ]);

    expect($search->user_type)->toBe($user->getMorphClass())
        ->and($search->user_id)->toBe((string) $user->getKey());
});
