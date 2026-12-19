<?php

declare(strict_types=1);

namespace App\Features\Registration\Notifications;

use App\Features\Events\Api\EventRegistrationNotifications;
use App\Features\Registration\Api\CheckInNotifier;

final readonly class EventNotificationCheckInNotifier implements CheckInNotifier
{
    public function __construct(private EventRegistrationNotifications $notifications) {}

    public function notifyConfirmed(string $checkinId): void
    {
        $this->notifications->checkInConfirmed($checkinId);
    }
}
