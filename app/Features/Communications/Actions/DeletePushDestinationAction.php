<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use App\Shared\Auth\AccountDirectory;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class DeletePushDestinationAction
{
    use AsAction;

    public function __construct(
        private FindPushDestinationByInstallationAction $findDestination,
        private AccountDirectory $accounts,
    ) {}

    public function handle(string $accountId, string $installationId): void
    {

        DB::transaction(function () use ($accountId, $installationId): void {
            $this->accounts->lockForUpdate($accountId);

            $this->findDestination->handle($accountId, $installationId)?->delete();
        });
    }
}
