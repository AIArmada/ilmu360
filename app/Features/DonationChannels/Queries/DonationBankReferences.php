<?php

declare(strict_types=1);

namespace App\Features\DonationChannels\Queries;

use App\Features\DonationChannels\Models\DonationBank;

final readonly class DonationBankReferences
{
    public function count(DonationBank $bank): int
    {
        return (int) $bank->referencedChannels()->count();
    }

    public function exists(DonationBank $bank): bool
    {
        return $bank->referencedChannels()->exists();
    }
}
