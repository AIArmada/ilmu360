<?php

declare(strict_types=1);

namespace App\Features\Events\Contracts;

interface EventChangeNoticeNotifier
{
    public function notify(string $announcementId): void;
}
