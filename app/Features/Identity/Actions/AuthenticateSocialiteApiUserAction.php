<?php

declare(strict_types=1);

namespace App\Features\Identity\Actions;

use App\Features\Identity\Api\AccountAccess;
use App\Features\Identity\Api\AccountProfile;
use App\Features\Identity\Api\AccountSession;
use App\Features\Identity\Api\SignupAttributionContextResolver;
use App\Features\Identity\Api\SignupAttributionWorkflow;
use App\Features\Identity\Support\SocialiteProviderConfiguration;
use App\Features\ShareTracking\Api\SignupRecorder;
use App\Shared\ShareTracking\ShareRequestContext;
use App\Shared\Signals\SignalRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class AuthenticateSocialiteApiUserAction
{
    use AsAction;

    public function __construct(
        private ResolveSocialiteUserAction $resolveSocialiteUserAction,
        private AccountAccess $accounts,
        private SignupAttributionWorkflow $signupAttribution,
        private SignupAttributionContextResolver $attributionContext,
        private SignupRecorder $signupRecorder,
        private SignalRecorder $signals,
    ) {}

    /**
     * @return array{profile: AccountProfile, session: AccountSession, created_account: bool}
     */
    public function handle(string $provider, string $providerIdToken, string $deviceName, Request $request): array
    {
        if (! SocialiteProviderConfiguration::supportsTokenExchange($provider)) {
            throw ValidationException::withMessages([
                'provider' => [__('Google sign-in is not configured right now. Please try again later.')],
            ]);
        }

        if (strlen($providerIdToken) > 8192 || strlen($providerIdToken) <= 100
            || preg_match('/\A[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\z/D', $providerIdToken) !== 1) {
            throw ValidationException::withMessages(['id_token' => [__('A valid Google ID token is required.')]]);
        }

        try {
            /** @var AbstractProvider $socialiteProvider */
            $socialiteProvider = Socialite::driver($provider);

            $socialUser = $socialiteProvider
                ->stateless()
                ->userFromToken($providerIdToken);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'id_token' => [__('Unable to authenticate. Please try again.')],
            ]);
        }

        // The signup source and its attributed-or-unattributed receipt
        // freeze in one transaction: a failure after user creation must
        // never leave a receipt-less account open to late credit.
        $result = DB::transaction(function () use ($provider, $socialUser, $request, $deviceName): array {
            $resolved = $this->resolveSocialiteUserAction->handle($provider, $socialUser);

            if ($resolved['created_account']) {
                $this->signupAttribution->recordForNewAccount(
                    $resolved['profile']->id,
                    $this->attributionContext->resolve(),
                    true,
                );
                $this->signupRecorder->recordSignup($resolved['profile']->id, ShareRequestContext::fromRequest($request));
            }

            return [
                ...$resolved,
                'access_token' => $this->accounts->issueToken($resolved['profile']->id, $deviceName),
            ];
        });

        $profile = $result['profile'];
        $session = new AccountSession(
            accountId: $profile->id,
            accessToken: $result['access_token'],
        );

        $this->signals->record(
            eventName: 'auth.login',
            eventCategory: 'auth',
            actorId: $profile->id,
            properties: [
                'method' => $provider.'_api_token',
                'created_account' => $result['created_account'],
            ],
            request: $request,
        );

        return [
            'profile' => $profile,
            'session' => $session,
            'created_account' => $result['created_account'],
        ];
    }
}
