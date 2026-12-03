<?php

declare(strict_types=1);

namespace App\Features\Events\EntryPoints\Jobs;

use AIArmada\CommerceSupport\Contracts\OwnerScopedJob;
use AIArmada\CommerceSupport\Data\OwnerJobContext;
use AIArmada\CommerceSupport\Traits\OwnerContextJob;
use App\Features\Events\Contracts\EventReminderNotificationDispatch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DispatchEventReminderNotifications implements OwnerScopedJob, ShouldQueue
{
    use OwnerContextJob;
    use Queueable;

    public function ownerContext(): OwnerJobContext
    {
        return OwnerJobContext::explicitGlobal();
    }

    protected function performJob(): void
    {
        $notificationService = app(EventReminderNotificationDispatch::class);
        $notificationService->dispatchDueReminderNotifications();
    }
}
