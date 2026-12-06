<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\RecipientRouting\Actions\ManagePushDestinations;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class RemovePushDestinationAction
{
    use AsAction;

    public function __construct(private ManagePushDestinations $destinations, private ResolveNotificationRecipientModelAction $resolveRecipient) {}

    public function handle(string $accountId, string $destinationId): bool
    {
        if (! Str::isUuid($accountId) || ! Str::isUuid($destinationId)) {
            return false;
        }

        return $this->destinations->removeById($this->resolveRecipient->handle($accountId), $destinationId);
    }
}
