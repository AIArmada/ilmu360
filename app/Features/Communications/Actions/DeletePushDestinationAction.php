<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\RecipientRouting\Actions\ManagePushDestinations;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class DeletePushDestinationAction
{
    use AsAction;

    public function __construct(private ManagePushDestinations $destinations, private ResolveNotificationRecipientModelAction $resolveRecipient) {}

    public function handle(string $accountId, string $installationId): void
    {
        $this->destinations->deleteByInstallation($this->resolveRecipient->handle($accountId), $installationId);
    }
}
