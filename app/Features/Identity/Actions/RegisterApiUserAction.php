<?php

declare(strict_types=1);

namespace App\Features\Identity\Actions;

use App\Features\Identity\Api\AccountAccess;
use App\Features\Identity\Api\AccountSession;
use App\Shared\Signals\SignalRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class RegisterApiUserAction
{
    use AsAction;

    public function __construct(
        private AccountAccess $accounts,
        private RegisterNewAccountAction $registration,
        private SignalRecorder $signals,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(array $input, string $deviceName, Request $request): AccountSession
    {
        $session = DB::transaction(function () use ($input, $deviceName): AccountSession {
            $accountId = (string) $this->registration->handle($input)->getKey();

            return new AccountSession(
                accountId: $accountId,
                accessToken: $this->accounts->issueToken($accountId, $deviceName),
            );
        });

        $this->accounts->dispatchRegistered($session->accountId);

        $this->signals->record(
            eventName: 'auth.login',
            eventCategory: 'auth',
            actorId: $session->accountId,
            properties: [
                'method' => 'api_token',
                'created_account' => true,
            ],
            request: $request,
        );

        return $session;
    }
}
