<?php

declare(strict_types=1);

namespace App\Features\Events\Contracts;

use Carbon\CarbonImmutable;

interface EventReminderNotificationDispatch
{
    public function dispatchDueReminderNotifications(?CarbonImmutable $now = null): void;
}
