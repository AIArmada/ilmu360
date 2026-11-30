<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use App\Features\Communications\Api\PushDestinationDetails;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class UpdatePushDestinationAction
{
    use AsAction;

    public function __construct(
        private FindPushDestinationByInstallationAction $findDestination,
        private SyncPushDestinationDetailsAction $syncDestination,
    ) {}

    public function handle(string $accountId, string $installationId, PushDestinationDetails $details): ?CommunicationDestination
    {
        $destination = $this->findDestination->handle($accountId, $installationId);

        if (! $destination instanceof CommunicationDestination) {
            return null;
        }

        $this->syncDestination->handle($destination, $details);

        return $destination->fresh() ?? $destination;
    }
}
