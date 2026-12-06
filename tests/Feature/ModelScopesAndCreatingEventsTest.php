<?php

use AIArmada\CommerceSupport\Features\UserPreferences\Actions\CreateSavedSearch;
use App\Features\References\Models\Reference;
use App\Features\Reports\Models\Report;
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

it('sets reporter_type to user morph class on report creation', function () {
    $user = User::factory()->create();

    $report = Report::factory()->create([
        'reporter_type' => null,
        'reporter_id' => $user->id,
    ]);

    expect($report->reporter_type)->toBe((new User)->getMorphClass());
});

it('does not override explicit reporter_type on report creation', function () {
    $report = Report::factory()->create([
        'reporter_type' => 'custom_bot',
        'reporter_id' => null,
    ]);

    expect($report->reporter_type)->toBe('custom_bot');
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
