<?php

namespace App\Providers;

use App\Features\Identity\EntryPoints\Fortify\CreateNewUser;
use App\Features\Identity\EntryPoints\Fortify\RecordSuccessfulLogin;
use App\Features\Identity\EntryPoints\Fortify\ResetUserPassword;
use App\Features\Identity\EntryPoints\Fortify\TwoFactorLoginResponse;
use App\Shared\Auth\AuthenticationThrottleIdentity;
use App\Shared\Auth\IntendedRedirect;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\AttemptToAuthenticate;
use Laravel\Fortify\Actions\CanonicalizeUsername;
use Laravel\Fortify\Actions\EnsureLoginIsNotThrottled;
use Laravel\Fortify\Actions\PrepareAuthenticatedSession;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse as TwoFactorLoginResponseContract;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(TwoFactorLoginResponseContract::class, TwoFactorLoginResponse::class);

        $this->app->instance(LogoutResponseContract::class, new class implements LogoutResponseContract
        {
            /** @param mixed $request */
            public function toResponse($request): mixed
            {
                if (! $request instanceof Request) {
                    return redirect()->route('home');
                }

                return redirect()->to(IntendedRedirect::logoutTarget($request));
            }
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(TwoFactorAuthenticationChallenged::class, static function (): void {
            if (request()->hasSession()) {
                request()->session()->forget('login.socialite');
            }
        });

        $this->configureActions();
        $this->configureViews();
        $this->configureAuthenticationPipeline();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(function () {
            $redirectTarget = IntendedRedirect::captureFromRequest(request());

            return view('livewire.auth.login', [
                'redirectTarget' => $redirectTarget,
            ]);
        });
        Fortify::verifyEmailView(fn () => view('livewire.auth.verify-email'));
        Fortify::twoFactorChallengeView(fn () => view('livewire.auth.two-factor-challenge'));
        Fortify::confirmPasswordView(fn () => view('livewire.auth.confirm-password'));
        Fortify::registerView(function () {
            $redirectTarget = IntendedRedirect::captureFromRequest(request());

            return view('livewire.auth.register', [
                'redirectTarget' => $redirectTarget,
            ]);
        });
        Fortify::resetPasswordView(fn () => view('livewire.auth.reset-password'));
        Fortify::requestPasswordResetLinkView(fn () => view('livewire.auth.forgot-password'));
    }

    private function configureAuthenticationPipeline(): void
    {
        Fortify::authenticateThrough(fn (Request $request): array => array_values(array_filter([
            config('fortify.limiters.login') ? null : EnsureLoginIsNotThrottled::class,
            config('fortify.lowercase_usernames') ? CanonicalizeUsername::class : null,
            Features::enabled(Features::twoFactorAuthentication()) ? RedirectIfTwoFactorAuthenticatable::class : null,
            AttemptToAuthenticate::class,
            PrepareAuthenticatedSession::class,
            RecordSuccessfulLogin::class,
        ])));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('account-verification', function (Request $request) {
            $operation = $request->routeIs('verification.verify') ? 'verify' : 'resend';

            return Limit::perMinute(6)->by($operation.'|'.($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(5)->by($request->session()->get('login.id')));

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(AuthenticationThrottleIdentity::normalize($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });
    }
}
