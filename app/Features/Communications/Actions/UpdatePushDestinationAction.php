<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use App\Features\Communications\Api\PushDestinationDetails;
use App\Shared\Auth\AccountDirectory;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class UpdatePushDestinationAction
{
    use AsAction;

    public function __construct(
        private FindPushDestinationByInstallationAction $findDestination,
        private SyncPushDestinationDetailsAction $syncDestination,
        private AccountDirectory $accounts,
    ) {}

    public function handle(string $accountId, string $installationId, PushDestinationDetails $details): ?CommunicationDestination
    {

        return DB::transaction(function () use ($accountId, $installationId, $details): ?CommunicationDestination {
            $this->accounts->lockForUpdate($accountId);

            $destination = $this->findDestination->handle($accountId, $installationId);

            if (! $destination instanceof CommunicationDestination) {
                return null;
            }

            $this->syncDestination->handle($destination, $details);

            return $destination->fresh() ?? $destination;
        });
    }
}
