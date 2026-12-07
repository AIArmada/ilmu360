<?php

use AIArmada\Communications\Contracts\PreferenceResolver;
use AIArmada\Communications\Enums\NotificationFamily;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

it('uses canonical recipient morph and exact family rules for notification eligibility', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->putJson('/api/v1/notification-settings', [
        'settings' => ['channels' => ['in_app', 'email']],
        'families' => ['event_updates' => ['enabled' => false]],
    ])->assertOk();

    $resolver = app(PreferenceResolver::class);
    $id = (string) $user->getKey();
    $category = NotificationFamily::EventUpdate->value;

    expect($resolver->isEnabled($user->getMorphClass(), $id, 'mail', $category))->toBeFalse()
        ->and($resolver->isEnabled(User::class, $id, 'mail', $category))->toBeFalse()
        ->and($resolver->isOptedIn(User::class, $id, 'mail', $category))->toBeTrue();

    $this->putJson('/api/v1/notification-settings', [
        'families' => ['event_updates' => ['enabled' => true]],
    ])->assertOk();

    expect($resolver->isEnabled($user->getMorphClass(), $id, 'mail', $category))->toBeTrue()
        ->and($resolver->isEnabled(User::class, $id, 'mail', $category))->toBeTrue()
        ->and($resolver->isEnabled(User::class, $id, 'push', $category))->toBeFalse()
        ->and($resolver->isOptedIn(User::class, $id, 'push', $category))->toBeFalse();
});
