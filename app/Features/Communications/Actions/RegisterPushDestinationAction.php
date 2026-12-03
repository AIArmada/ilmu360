<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use App\Features\Communications\Api\NotificationChannel;
use App\Features\Communications\Api\PushDestinationDetails;
use App\Shared\Auth\AccountDirectory;
use App\Shared\Auth\UserMorphType;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class RegisterPushDestinationAction
{
    use AsAction;

    public function __construct(
        private FindPushDestinationByInstallationAction $findDestination,
        private SyncPushDestinationDetailsAction $syncDestination,
        private UserMorphType $userMorphType,
        private AccountDirectory $accounts,
    ) {}

    public function handle(string $accountId, string $installationId, PushDestinationDetails $details): CommunicationDestination
    {

        return DB::transaction(function () use ($accountId, $installationId, $details): CommunicationDestination {
            $this->accounts->lockForUpdate($accountId);

            $destination = $this->findDestination->handle($accountId, $installationId);

            if (! $destination instanceof CommunicationDestination) {
                $destination = new CommunicationDestination;
                $destination->forceFill([
                    'recipient_type' => $this->userMorphType->morphClass(),
                    'recipient_id' => $accountId,
                    'channel' => NotificationChannel::Push->value,
                    'address' => $installationId,
                ]);
            }

            $destination->forceFill(['is_primary' => false]);

            return $this->syncDestination->handle($destination, $details);
        });
    }
}
