<?php

declare(strict_types=1);

namespace App\Features\Events\Api\Data;

final readonly class EventChangeAudienceSummary
{
    /**
     * @param  array<string, int>  $financialTotals
     */
    public function __construct(
        public int $savedCount = 0,
        public int $goingCount = 0,
        public int $registrationCount = 0,
        public int $paidRegistrationCount = 0,
        public int $waitlistCount = 0,
        public int $checkInCount = 0,
        public int $passCount = 0,
        public int $totalRecipientCount = 0,
        public array $financialTotals = [],
    ) {}

    public function confirmedDemand(): int
    {
        return max($this->registrationCount, $this->goingCount, $this->checkInCount);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'saved_count' => $this->savedCount,
            'going_count' => $this->goingCount,
            'registration_count' => $this->registrationCount,
            'paid_registration_count' => $this->paidRegistrationCount,
            'waitlist_count' => $this->waitlistCount,
            'check_in_count' => $this->checkInCount,
            'pass_count' => $this->passCount,
            'total_recipient_count' => $this->totalRecipientCount,
            'financial_totals' => $this->financialTotals,
        ];
    }
}
