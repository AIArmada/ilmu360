<?php

namespace App\Features\Identity\EntryPoints\Http;

use App\Features\Identity\Actions\RecordSuccessfulLoginAction;
use App\Features\Identity\Actions\ResolveSocialiteUserAction;
use App\Features\Identity\Api\AccountProfile;
use App\Features\Identity\Api\GuestSubmissionNotice;
use App\Features\Identity\Api\SignupAttributionContextResolver;
use App\Features\Identity\Api\SignupAttributionWorkflow;
use App\Features\Identity\Persistence\OAuthTransactionStore;
use App\Features\Identity\Support\SocialiteProviderConfiguration;
use App\Features\ShareTracking\Api\SignupRecorder;
use App\Models\User;
use App\Shared\Auth\AccountDirectory;
use App\Shared\Auth\IntendedRedirect;
use App\Shared\ShareTracking\ShareRequestContext;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Features;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider as OAuthTwoProvider;
use Symfony\Component\HttpFoundation\RedirectResponse;

class SocialiteController extends Controller
{
    public function redirect(
        string $provider,
        SignupAttributionContextResolver $attributionContext,
    ): RedirectResponse {
        $intended = IntendedRedirect::captureFromRequest(request());

        if (! SocialiteProviderConfiguration::isConfigured($provider)) {
            return $this->loginErrorRedirect($provider, 'unconfigured');
        }

        $existingVerifier = request()->cookie(OAuthTransactionStore::VERIFIER_COOKIE);

        $issued = OAuthTransactionStore::issueState(
            $provider,
            $intended,
            is_string($existingVerifier) && $existingVerifier !== '' ? $existingVerifier : null,
            $attributionContext->resolve(),
        );

        $socialiteProvider = Socialite::driver($provider);

        if ($socialiteProvider instanceof OAuthTwoProvider) {
            // Stateless driver: the OAuth state lives in the server-side
            // transaction store instead of the session, so the callback keeps
            // working when it arrives on a different hostname (the
            // dev.ilmu360.com tunnel bridge) than the one that started the flow.
            // The custom `state` parameter below is deliberate: with a stateless
            // driver Socialite does not set `state` itself, so the parameter
            // bag is the only way to send our opaque value to the provider.
            $socialiteProvider->stateless();
            $socialiteProvider->with(array_filter([
                'state' => $issued['state'],
                'prompt' => $provider === 'google' ? 'select_account' : null,
            ]));
        }

        $redirect = $socialiteProvider->redirect();
        $redirect->headers->setCookie(OAuthTransactionStore::verifierCookie($issued['verifier']));

        return $redirect;
    }

    public function callback(
        string $provider,
        ResolveSocialiteUserAction $resolveSocialiteUserAction,
        SignupAttributionWorkflow $signupAttribution,
        SignupRecorder $signupRecorder,
    ): RedirectResponse {
        if (! SocialiteProviderConfiguration::isConfigured($provider)) {
            return $this->loginErrorRedirect($provider, 'unconfigured');
        }

        $state = request()->input('state');
        $transaction = is_string($state) ? OAuthTransactionStore::consumeState($state, $provider) : null;

        if ($transaction === null) {
            return $this->loginErrorRedirect($provider, 'expired', ['reason' => 'state_invalid']);
        }

        $bridge = SocialiteProviderConfiguration::usesCrossDomainCallback($provider);

        if (! $bridge && ! OAuthTransactionStore::verifierMatches(
            request()->cookie(OAuthTransactionStore::VERIFIER_COOKIE),
            $transaction['verifier_hash']
        )) {
            return $this->loginErrorRedirect($provider, 'expired', ['reason' => 'callback_verifier_mismatch']);
        }

        try {
            $socialiteProvider = Socialite::driver($provider);

            if ($socialiteProvider instanceof OAuthTwoProvider) {
                $socialiteProvider->stateless();
            }

            $socialUser = $socialiteProvider->user();
        } catch (\Throwable $exception) {
            return $this->loginErrorRedirect($provider, 'failed', [
                'exception' => $exception::class,
            ]);
        }

        try {
            $result = DB::transaction(function () use ($resolveSocialiteUserAction, $provider, $socialUser, $transaction, $signupAttribution, $signupRecorder): array {
                $resolved = $resolveSocialiteUserAction->handle($provider, $socialUser);

                if ($resolved['created_account']) {
                    $signupAttribution->recordForNewAccount(
                        $resolved['profile']->id,
                        $transaction['signup_attribution_context'],
                        true,
                    );
                    $signupRecorder->recordSignup($resolved['profile']->id, ShareRequestContext::current());
                }

                return $resolved;
            });
        } catch (ValidationException) {
            return $this->loginErrorRedirect($provider, 'failed', ['reason' => 'account_link_rejected']);
        }
        $profile = $result['profile'];
        $createdAccount = $result['created_account'];

        if ($bridge) {
            $token = OAuthTransactionStore::issueHandoff(
                $provider,
                $profile->id,
                $createdAccount,
                $transaction['intended'],
                $transaction['verifier_hash']
            );

            $completePath = route('socialite.complete', ['provider' => $provider], absolute: false);

            return redirect()->away(
                rtrim((string) config('app.url'), '/').$completePath.'?token='.urlencode($token)
            );
        }

        $this->setIntendedRedirect($transaction['intended']);

        return $this->loginUser($profile, $provider, $createdAccount);
    }

    public function complete(string $provider, AccountDirectory $accounts): RedirectResponse
    {
        if (! SocialiteProviderConfiguration::isConfigured($provider)) {
            return $this->loginErrorRedirect($provider, 'unconfigured');
        }

        $token = request()->input('token');
        $handoff = is_string($token) ? OAuthTransactionStore::consumeHandoff($token, $provider) : null;

        if ($handoff === null) {
            return $this->loginErrorRedirect($provider, 'expired', ['reason' => 'handoff_invalid']);
        }

        if (! OAuthTransactionStore::verifierMatches(
            request()->cookie(OAuthTransactionStore::VERIFIER_COOKIE),
            $handoff['verifier_hash']
        )) {
            return $this->loginErrorRedirect($provider, 'expired', ['reason' => 'complete_verifier_mismatch']);
        }

        $profile = $accounts->profile($handoff['user_id']);

        if (! $profile instanceof AccountProfile) {
            return $this->loginErrorRedirect($provider, 'failed', ['reason' => 'user_missing']);
        }

        $this->setIntendedRedirect($handoff['intended']);

        return $this->loginUser($profile, $provider, $handoff['created_account']);
    }

    public function error(string $code): RedirectResponse
    {
        return redirect()->route('login')->with('toast', [
            'type' => 'error',
            'message' => $this->errorMessage($code),
        ]);
    }

    /**
     * @param  array<string, string>  $context
     */
    private function loginErrorRedirect(string $provider, string $error, array $context = []): RedirectResponse
    {
        Log::warning('Socialite sign-in failed', [
            'provider' => $provider,
            'code' => $error,
            'step' => request()->route()?->getName() ?? 'unknown',
            'host' => request()->getHost(),
            'verifier_present' => request()->hasCookie(OAuthTransactionStore::VERIFIER_COOKIE),
            ...$context,
        ]);

        if ($this->needsErrorCarry($provider)) {
            $errorPath = route('socialite.error', ['code' => $error], absolute: false);

            return redirect()->away(rtrim((string) config('app.url'), '/').$errorPath);
        }

        return redirect()->route('login')->with('toast', [
            'type' => 'error',
            'message' => $this->errorMessage($error),
        ]);
    }

    private function needsErrorCarry(string $provider): bool
    {
        if (! SocialiteProviderConfiguration::usesCrossDomainCallback($provider)) {
            return false;
        }

        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        return ! is_string($appHost)
            || strtolower(request()->getHost()) !== strtolower($appHost);
    }

    private function errorMessage(string $error): string
    {
        return match ($error) {
            'unconfigured' => __('Google sign-in is not configured right now. Please try again later.'),
            'expired' => __('Your sign-in session expired. Please try again.'),
            default => __('Unable to authenticate. Please try again.'),
        };
    }

    private function setIntendedRedirect(?string $intended): void
    {
        $sessionIntended = session('url.intended');
        $sessionIntended = is_string($sessionIntended) ? $sessionIntended : null;

        request()->session()->put('url.intended', IntendedRedirect::sanitize($intended)
            ?? IntendedRedirect::sanitize($sessionIntended)
            ?? route('home'));
    }

    private function loginUser(AccountProfile $profile, string $provider, bool $createdAccount): RedirectResponse
    {
        $user = User::query()->findOrFail($profile->id);
        $session = request()->session();

        if (Features::enabled(Features::twoFactorAuthentication()) && $user->hasEnabledTwoFactorAuthentication()) {
            if (Auth::check()) {
                Auth::logout();
            }

            $session->regenerate();
            $session->put([
                'login.id' => $user->getKey(),
                'login.remember' => true,
            ]);

            TwoFactorAuthenticationChallenged::dispatch($user);
            $session->put('login.socialite', [
                'account_id' => $profile->id,
                'provider' => $provider,
                'created_account' => $createdAccount,
            ]);

            return redirect()->route('two-factor.login');
        }

        $session->forget(['login.id', 'login.remember', 'login.socialite']);
        Auth::login($user, remember: true);
        GuestSubmissionNotice::flash(app(RecordSuccessfulLoginAction::class)->handle($user, request(), $provider, $createdAccount));

        Log::info('Socialite sign-in completed', [
            'provider' => $provider,
            'created_account' => $createdAccount,
        ]);

        return redirect()->intended(route('home'));
    }
}
