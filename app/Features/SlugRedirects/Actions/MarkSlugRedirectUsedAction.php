<?php

declare(strict_types=1);

namespace App\Features\SlugRedirects\Actions;

use App\Features\SlugRedirects\Models\SlugRedirect;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final class MarkSlugRedirectUsedAction
{
    use AsAction;

    public function handle(string $redirectId): void
    {
        if (! Str::isUuid($redirectId)) {
            return;
        }

        SlugRedirect::query()->whereKey($redirectId)->increment('redirect_count', 1, [
            'last_redirected_at' => now(),
        ]);
    }
}
