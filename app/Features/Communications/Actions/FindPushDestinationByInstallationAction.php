<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\RecipientRouting\Actions\ManagePushDestinations;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use App\Shared\Auth\AccountDirectory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class FindPushDestinationByInstallationAction
{
    use AsAction;

    public function __construct(private ManagePushDestinations $destinations, private AccountDirectory $accounts) {}

    public function handle(string $accountId, string $installationId): ?CommunicationDestination
    {
        if (! Str::isUuid($accountId)) {
            return null;
        }

        $recipient = $this->accounts->resolveNotifiable($accountId);

        return $recipient instanceof Model ? $this->destinations->findByInstallation($recipient, $installationId) : null;
    }
}
