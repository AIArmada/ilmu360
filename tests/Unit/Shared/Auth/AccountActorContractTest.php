<?php

use AIArmada\Authz\Features\Authorization\Models\Role;
use App\Features\Feedback\Api\FeedbackActor;
use App\Features\Identity\Support\GlobalRole;
use App\Models\User;
use App\Shared\Auth\AccountActor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

it('exposes global roles through the account actor contract', function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate(GlobalRole::SUPER_ADMIN, 'web'));

    expect($user)
        ->toBeInstanceOf(AccountActor::class)
        ->and($user->actorId())->toBe((string) $user->getKey())
        ->and($user->actorType())->toBe($user->getMorphClass())
        ->and($user->hasAnyGlobalRole([GlobalRole::SUPER_ADMIN]))->toBeTrue()
        ->and($user->hasAnyGlobalRole([GlobalRole::ADMIN]))->toBeFalse()
        ->and($user->hasAnyGlobalRole([GlobalRole::MODERATOR]))->toBeFalse();
});

it('implements feedback eligibility through the segregated feedback actor contract', function (): void {
    $user = User::factory()->create();

    expect($user)
        ->toBeInstanceOf(FeedbackActor::class)
        ->and($user->canSubmitAppFeedback())->toBeTrue()
        ->and($user->canSubmitDirectoryFeedback())->toBeTrue()
        ->and($user->directoryFeedbackBanMessage())->toBeString()
        ->and(new ReflectionClass(AccountActor::class)->hasMethod('canSubmitAppFeedback'))->toBeFalse();
});
