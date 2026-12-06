<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Authoring;

use AIArmada\Events\Features\Catalog\Actions\SyncEventSeatMapsAction as PackageSyncEventSeatMapsAction;
use AIArmada\Events\Features\Catalog\Models\Event as PackageEvent;

final readonly class SyncEventSeatMapsAction
{
    public function __construct(private PackageSyncEventSeatMapsAction $action) {}

    /** @param list<string> $seatMapIds */
    public function handle(PackageEvent $event, array $seatMapIds): void
    {
        $this->action->handle($event, $seatMapIds);
    }
}
