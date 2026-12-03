<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Contracts\OwnerScopedJob;
use AIArmada\CommerceSupport\Data\OwnerJobContext;
use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Events\Contracts\EventReminderNotificationDispatch;
use App\Features\Events\EntryPoints\Jobs\DispatchEventReminderNotifications;
use App\Features\Events\EntryPoints\Jobs\EscalatePendingEvents;
use App\Features\Referrals\EntryPoints\Jobs\QualifyReferralFromShareOutcomeJob;
use App\Features\Referrals\EntryPoints\Jobs\ReverseReferralRewardsForShareOutcomeJob;
use App\Features\ShareTracking\EntryPoints\Jobs\ProduceCommittedShareSignalJob;
use App\Models\User;

it('declares explicit global owner context on global coordinators', function (): void {
    $jobs = [
        new DispatchEventReminderNotifications,
        new EscalatePendingEvents,
        new QualifyReferralFromShareOutcomeJob('source-key'),
        new ReverseReferralRewardsForShareOutcomeJob('source-key', 'source-corrected'),
    ];

    foreach ($jobs as $job) {
        expect($job)->toBeInstanceOf(OwnerScopedJob::class)
            ->and($job->ownerContext()->isExplicitGlobal())->toBeTrue();
    }
});

it('serializes the committed share owner identity without a model payload', function (): void {
    $user = User::factory()->create();
    $job = new ProduceCommittedShareSignalJob(
        'touchpoint-id',
        new OwnerJobContext($user->getMorphClass(), (string) $user->getKey()),
    );

    $restored = unserialize(serialize($job));

    expect($restored)->toBeInstanceOf(ProduceCommittedShareSignalJob::class)
        ->and($restored->ownerContext()->ownerType)->toBe($user->getMorphClass())
        ->and($restored->ownerContext()->ownerId)->toBe((string) $user->getKey())
        ->and($restored->ownerContext()->isExplicitGlobal())->toBeFalse();
});

it('restores the previous owner even if a global reminder job fails', function (): void {
    $user = User::factory()->create();

    $transport = Mockery::mock(EventReminderNotificationDispatch::class);
    $transport->shouldReceive('dispatchDueReminderNotifications')->once()->andReturnUsing(function (): never {
        expect(OwnerContext::resolve())->toBeNull()
            ->and(OwnerContext::isExplicitGlobal())->toBeTrue();

        throw new RuntimeException('reminder failure');
    });
    app()->instance(EventReminderNotificationDispatch::class, $transport);

    OwnerContext::withOwner($user, function () use ($user): void {
        expect(fn () => (new DispatchEventReminderNotifications)->handle())->toThrow(RuntimeException::class, 'reminder failure')
            ->and(OwnerContext::resolve()?->is($user))->toBeTrue();
    });
});
