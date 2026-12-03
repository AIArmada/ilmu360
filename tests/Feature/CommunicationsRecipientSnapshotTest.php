<?php

declare(strict_types=1);

use AIArmada\Communications\Contracts\RecipientSnapshotResolver;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

it('uses the canonical persisted recipient identity and user preferences', function (): void {
    $user = User::factory()->create();

    $snapshot = app(RecipientSnapshotResolver::class)->resolve($user);

    expect($snapshot->identifier)->toBe((string) $user->getKey())
        ->and($snapshot->displayName)->toBe($user->name)
        ->and($snapshot->email)->toBe($user->email)
        ->and($snapshot->locale)->toBe($user->preferredLocale())
        ->and($snapshot->timezone)->toBe($user->preferredTimezone());
});

it('reads optional attributes without invoking arbitrary recipient methods', function (): void {
    $recipient = new class extends Model
    {
        public $incrementing = false;

        protected $keyType = 'string';
    };
    $recipient->forceFill(['id' => 'recipient-1', 'name' => 'Recipient']);

    $snapshot = app(RecipientSnapshotResolver::class)->resolve($recipient);

    expect($snapshot->identifier)->toBe('recipient-1')
        ->and($snapshot->displayName)->toBe('Recipient')
        ->and($snapshot->email)->toBeNull()
        ->and($snapshot->timezone)->toBeNull();
});

it('rejects a recipient without a stable model identity', function (): void {
    expect(fn () => app(RecipientSnapshotResolver::class)->resolve(new stdClass))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(RecipientSnapshotResolver::class)->resolve(new User))
        ->toThrow(InvalidArgumentException::class);
});
