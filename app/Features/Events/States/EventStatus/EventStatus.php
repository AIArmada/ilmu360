<?php

declare(strict_types=1);

namespace App\Features\Events\States\EventStatus;

use App\Features\Events\Models\Event;
use App\Platform\State\StateMetadata;
use Spatie\ModelStates\State;
use Spatie\ModelStates\StateConfig;

/**
 * @extends State<Event>
 */
abstract class EventStatus extends State
{
    use StateMetadata;

    #[\Override]
    public static function config(): StateConfig
    {
        return parent::config()
            ->default(Draft::class)
            ->registerState([
                Approved::class,
                Cancelled::class,
                Draft::class,
                NeedsChanges::class,
                Pending::class,
                Rejected::class,
            ])
            ->allowTransition(Draft::class, Pending::class, Transitions\SubmitForModeration::class)
            ->allowTransition(NeedsChanges::class, Pending::class, Transitions\SubmitForModeration::class)
            ->allowTransition(Pending::class, Approved::class, Transitions\ApproveEvent::class)
            ->allowTransition(Pending::class, NeedsChanges::class, Transitions\RequestChanges::class)
            ->allowTransition(Pending::class, Rejected::class, Transitions\RejectEvent::class)
            ->allowTransition(Pending::class, Cancelled::class, Transitions\CancelEvent::class)
            ->allowTransition(Approved::class, Cancelled::class, Transitions\CancelEvent::class)
            ->allowTransition(Cancelled::class, Pending::class, Transitions\RemoderateEvent::class)
            ->allowTransition(Approved::class, Pending::class, Transitions\RemoderateEvent::class)
            ->allowTransition(Rejected::class, Pending::class, Transitions\ReconsiderEvent::class)
            ->allowTransition(Rejected::class, Draft::class, Transitions\RevertToDraft::class)
            ->allowTransition(NeedsChanges::class, Draft::class, Transitions\RevertToDraft::class)
            ->allowTransition(Cancelled::class, Draft::class, Transitions\RevertToDraft::class);
    }
}
