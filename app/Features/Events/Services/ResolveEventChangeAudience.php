<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use App\Features\Events\Api\Data\EventChangeAudienceSummary;
use App\Features\Events\Models\Event;
use App\Features\Registration\Api\RegistrationNotificationAudience;
use App\Models\User;
use BackedEnum;

final readonly class ResolveEventChangeAudience
{
    public function resolve(Event $event): EventChangeAudienceSummary
    {
        $userType = (new User)->getMorphClass();
        $saved = $event->savedBy()->where('bookmarker_type', $userType)->get(['bookmarker_type', 'bookmarker_id']);
        $going = $event->goingBy()->where('responder_type', $userType)->get(['responder_type', 'responder_id']);
        $registrations = $event->registrations()->get([
            'id',
            'registrant_type',
            'registrant_id',
            'status',
            'total_amount',
            'currency',
        ]);

        $recipientKeys = [];
        $registrationCount = 0;
        $paidRegistrationCount = 0;
        $waitlistCount = 0;
        $financialTotals = [];

        foreach ($saved as $bookmark) {
            $recipientKeys[$this->recipientKey(
                (string) $bookmark->getAttribute('bookmarker_type'),
                (string) $bookmark->getAttribute('bookmarker_id'),
            )] = true;
        }

        foreach ($going as $response) {
            $recipientKeys[$this->recipientKey(
                (string) $response->getAttribute('responder_type'),
                (string) $response->getAttribute('responder_id'),
            )] = true;
        }

        foreach ($registrations as $registration) {
            $status = $this->statusValue($registration->getAttribute('status'));

            if (in_array($status, RegistrationNotificationAudience::WAITLIST_STATUSES, true)) {
                $waitlistCount++;
            } elseif (in_array($status, RegistrationNotificationAudience::ACTIVE_STATUSES, true)) {
                $registrationCount++;
            } else {
                continue;
            }

            $registrantKey = $this->recipientKey(
                (string) $registration->getAttribute('registrant_type'),
                (string) $registration->getAttribute('registrant_id'),
            );

            if ($registration->getAttribute('registrant_type') === $userType && filled($registration->getAttribute('registrant_id'))) {
                $recipientKeys[$registrantKey] = true;
            }

            $amount = (int) $registration->getAttribute('total_amount');

            if ($amount > 0 && in_array($status, RegistrationNotificationAudience::ACTIVE_STATUSES, true)) {
                $paidRegistrationCount++;
                $currency = strtoupper((string) $registration->getAttribute('currency')) ?: 'MYR';
                $financialTotals[$currency] = ($financialTotals[$currency] ?? 0) + $amount;
            }
        }

        $checkInCount = (int) $event->checkins()->count();
        $passCount = $this->registrationPassCount($event);

        return new EventChangeAudienceSummary(
            savedCount: $saved->count(),
            goingCount: $going->count(),
            registrationCount: $registrationCount,
            paidRegistrationCount: $paidRegistrationCount,
            waitlistCount: $waitlistCount,
            checkInCount: $checkInCount,
            passCount: $passCount,
            totalRecipientCount: count($recipientKeys),
            financialTotals: $financialTotals,
        );
    }

    private function recipientKey(string $type, string $id): string
    {
        return $type.':'.$id;
    }

    private function statusValue(mixed $status): string
    {
        if ($status instanceof BackedEnum) {
            return (string) $status->value;
        }

        if (is_object($status) && method_exists($status, 'getValue')) {
            return (string) $status->getValue();
        }

        return (string) $status;
    }

    private function registrationPassCount(Event $event): int
    {
        return (int) $event->registrations()
            ->withCount('passes')
            ->get()
            ->sum(static fn (object $registration): int => (int) ($registration->getAttribute('passes_count') ?? 0));
    }
}
