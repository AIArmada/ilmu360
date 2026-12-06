<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\RecipientRouting\Actions\ManagePushDestinations;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use App\Features\Communications\Api\PushDestinationDetails;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class RegisterPushDestinationAction
{
    use AsAction;

    public function __construct(private ManagePushDestinations $destinations, private ResolveNotificationRecipientModelAction $resolveRecipient) {}

    public function handle(string $accountId, string $installationId, PushDestinationDetails $details): CommunicationDestination
    {
        return $this->destinations->register($this->resolveRecipient->handle($accountId), $installationId, $details->toPackageData());
    }
}
