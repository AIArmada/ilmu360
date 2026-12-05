<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\RecipientRouting\Actions\ManagePushDestinations;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use App\Shared\Auth\AccountDirectory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class ResolvePushDestinationsAction
{
    use AsAction;

    public function __construct(private ManagePushDestinations $destinations, private AccountDirectory $accounts) {}

    /** @return Collection<int, CommunicationDestination> */
    public function handle(string $accountId, bool $orderByLastSeen): Collection
    {
        if (! Str::isUuid($accountId)) {
            return new Collection;
        }

        $recipient = $this->accounts->resolveNotifiable($accountId);

        return $recipient instanceof Model ? $this->destinations->resolveActive($recipient, $orderByLastSeen) : new Collection;
    }
}
