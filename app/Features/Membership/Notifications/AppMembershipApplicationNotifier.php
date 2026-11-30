<?php

declare(strict_types=1);

namespace App\Features\Membership\Notifications;

use AIArmada\Membership\Contracts\MembershipApplicationNotifier;
use AIArmada\Membership\Data\MembershipApplicationData;

class AppMembershipApplicationNotifier implements MembershipApplicationNotifier
{
    public function notifySubmitted(MembershipApplicationData $application): void {}

    public function notifyApproved(MembershipApplicationData $application): void {}

    public function notifyRejected(MembershipApplicationData $application): void {}
}
