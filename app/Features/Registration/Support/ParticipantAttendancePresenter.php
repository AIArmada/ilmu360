<?php

declare(strict_types=1);

namespace App\Features\Registration\Support;

use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceStatus;

final readonly class ParticipantAttendancePresenter
{
    public static function label(ParticipantAttendanceStatus $status): string
    {
        return match ($status) {
            ParticipantAttendanceStatus::Attended => __('Attended'),
            ParticipantAttendanceStatus::DidNotAttend => __('Did not attend'),
            ParticipantAttendanceStatus::NotRecorded => __('Not recorded yet'),
        };
    }
}
