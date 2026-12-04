<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use App\Features\Communications\Api\NotificationChannel;
use App\Shared\Auth\AccountDirectory;
use App\Shared\Auth\UserMorphType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class RemovePushDestinationAction
{
    use AsAction;

    public function __construct(
        private UserMorphType $userMorphType,
        private AccountDirectory $accounts,
    ) {}

    public function handle(string $accountId, string $destinationId): bool
    {

        if (! Str::isUuid($accountId) || ! Str::isUuid($destinationId)) {
            return false;
        }

        return DB::transaction(function () use ($accountId, $destinationId): bool {
            $this->accounts->lockForUpdate($accountId);

            $destination = CommunicationDestination::query()
                ->where('recipient_type', $this->userMorphType->morphClass())
                ->where('recipient_id', $accountId)
                ->where('channel', NotificationChannel::Push->value)
                ->whereKey($destinationId)
                ->first();

            if (! $destination instanceof CommunicationDestination) {
                return false;
            }

            return $destination->delete() === true;
        });
    }
}
