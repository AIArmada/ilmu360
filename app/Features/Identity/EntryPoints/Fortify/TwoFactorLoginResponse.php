<?php

declare(strict_types=1);

namespace App\Features\Identity\EntryPoints\Fortify;

use App\Features\Identity\Actions\RecordSuccessfulLoginAction;
use App\Features\Identity\Api\GuestSubmissionNotice;
use App\Models\User;
use Illuminate\Http\Request;
use Laravel\Fortify\Http\Responses\TwoFactorLoginResponse as BaseTwoFactorLoginResponse;
use Symfony\Component\HttpFoundation\Response;

final class TwoFactorLoginResponse extends BaseTwoFactorLoginResponse
{
    /** @param mixed $request */
    #[\Override]
    public function toResponse($request): Response
    {
        if ($request instanceof Request) {
            $context = $request->session()->pull('login.socialite');
            $user = $request->user();

            if ($user instanceof User) {
                $socialite = is_array($context) && ($context['account_id'] ?? null) === (string) $user->getKey();
                $method = $socialite && is_string($context['provider'] ?? null) ? $context['provider'] : 'password';
                GuestSubmissionNotice::flash(app(RecordSuccessfulLoginAction::class)->handle($user, $request, $method, $socialite && ($context['created_account'] ?? false) === true));
            }
        }

        return parent::toResponse($request);
    }
}
