<?php

declare(strict_types=1);

namespace App\Features\Identity\Api;

final readonly class GuestSubmissionNotice
{
    public static function flash(int $claimed): void
    {
        if ($claimed <= 0 || ! request()->hasSession()) {
            return;
        }

        session()->flash('toast', [
            'type' => 'success',
            'message' => trans_choice(
                'We linked :count past submission to your account.|We linked :count past submissions to your account.',
                $claimed
            ),
        ]);
    }
}
