<?php

declare(strict_types=1);

use App\Features\Identity\Notifications\VerifyEmailNotification;
use App\Features\Identity\Notifications\WelcomeNotification;
use App\Models\User;
use Illuminate\Support\Facades\Notification;

it('sends welcome and verification emails when a new web user registers', function () {
    Notification::fake();

    $response = $this->post('/register', [
        'name' => 'Web User',
        'email' => 'web-user@example.test',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $response->assertRedirect('/dashboard');

    $user = User::query()->where('email', 'web-user@example.test')->firstOrFail();

    Notification::assertSentToTimes($user, VerifyEmailNotification::class, 1);
    Notification::assertSentToTimes($user, WelcomeNotification::class, 1);
});

it('never verifies a replacement email using a stale account instance', function (): void {
    $user = User::factory()->unverified()->create(['email' => 'original@example.test']);
    $current = User::query()->findOrFail($user->getKey());
    $current->forceFill(['email' => 'replacement@example.test'])->save();

    expect($user->markEmailAsVerified())->toBeFalse()
        ->and($user->fresh()->email_verified_at)->toBeNull()
        ->and($current->markEmailAsVerified())->toBeTrue()
        ->and($current->fresh()->hasVerifiedEmail())->toBeTrue();
});

it('does not claim successful verification when the database write is vetoed', function (): void {
    $user = User::factory()->unverified()->create();
    User::saving(static fn (): bool => false);

    expect($user->markEmailAsVerified())->toBeFalse()
        ->and($user->fresh()->email_verified_at)->toBeNull()
        ->and(fn () => app(\App\Features\Identity\Api\AccountAccess::class)->markEmailVerified((string) $user->getKey()))->toThrow(RuntimeException::class, 'Email verification was not persisted.');
});
