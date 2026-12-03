<?php

declare(strict_types=1);

namespace App\Features\DonationChannels\Actions;

use App\Features\DonationChannels\Models\DonationChannel;
use Illuminate\Support\Str;

final readonly class RestoreDonationChannelVerifierAction
{
    /**
     * @param  list<string>  $channelIds
     */
    public function handle(string $accountId, array $channelIds): void
    {
        if (! Str::isUuid($accountId)) {
            return;
        }

        $channelIds = array_values(array_unique(array_filter($channelIds, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));
        sort($channelIds);

        foreach (array_chunk($channelIds, 500) as $batch) {
            DonationChannel::query()
                ->whereKey($batch)
                ->whereNull('verified_by')
                ->update(['verified_by' => $accountId]);
        }
    }
}
