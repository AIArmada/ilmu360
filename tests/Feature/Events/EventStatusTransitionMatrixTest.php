<?php

declare(strict_types=1);

use App\Features\Events\States\EventStatus\EventStatus;
use App\Features\Events\States\EventStatus\Transitions\ApproveEvent;
use App\Features\Events\States\EventStatus\Transitions\CancelEvent;
use App\Features\Events\States\EventStatus\Transitions\ReconsiderEvent;
use App\Features\Events\States\EventStatus\Transitions\RejectEvent;
use App\Features\Events\States\EventStatus\Transitions\RemoderateEvent;
use App\Features\Events\States\EventStatus\Transitions\RequestChanges;
use App\Features\Events\States\EventStatus\Transitions\RevertToDraft;
use App\Features\Events\States\EventStatus\Transitions\SubmitForModeration;

it('defines exactly the editorial moderation transition matrix and transition effects', function (): void {
    $matrix = [
        'draft' => ['pending' => SubmitForModeration::class],
        'pending' => [
            'approved' => ApproveEvent::class,
            'needs_changes' => RequestChanges::class,
            'rejected' => RejectEvent::class,
            'cancelled' => CancelEvent::class,
        ],
        'approved' => ['cancelled' => CancelEvent::class, 'pending' => RemoderateEvent::class],
        'needs_changes' => ['pending' => SubmitForModeration::class, 'draft' => RevertToDraft::class],
        'rejected' => ['pending' => ReconsiderEvent::class, 'draft' => RevertToDraft::class],
        'cancelled' => ['pending' => RemoderateEvent::class, 'draft' => RevertToDraft::class],
    ];
    $config = EventStatus::config();

    expect(array_map(static fn (string $state): string => $state::getMorphClass(), $config->registeredStates))
        ->toEqualCanonicalizing(array_keys($matrix));

    foreach ($matrix as $from => $allowed) {
        expect($config->transitionableStates($from))->toEqualCanonicalizing(array_keys($allowed));

        foreach (array_keys($matrix) as $to) {
            expect($config->isTransitionAllowed($from, $to))->toBe(array_key_exists($to, $allowed));

            if (isset($allowed[$to])) {
                expect($config->resolveTransitionClass($from, $to))->toBe($allowed[$to]);
            }
        }
    }
});
