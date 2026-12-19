<?php

declare(strict_types=1);

namespace App\Features\DonationChannels\Actions;

use App\Features\DonationChannels\Models\DonationChannel;

final readonly class DeleteDonationChannelAction
{
    public function handle(DonationChannel $donationChannel): bool
    {
        return $donationChannel->delete() === true;
    }
}
