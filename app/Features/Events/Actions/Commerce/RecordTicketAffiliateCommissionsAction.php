<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Commerce;

use AIArmada\Events\Features\Commerce\Actions\RecordTicketAffiliateCommissionsAction as RecordCommissions;
use App\Features\Events\Api\TicketAffiliateCommissions;

final readonly class RecordTicketAffiliateCommissionsAction implements TicketAffiliateCommissions
{
    public function __construct(private RecordCommissions $record) {}

    /**
     * @param  list<string>  $registrationIds
     * @return list<string>
     */
    public function recordForCheckout(string $checkoutSessionId, array $registrationIds): array
    {
        return $this->record->recordForCheckout($checkoutSessionId, $registrationIds);
    }
}
