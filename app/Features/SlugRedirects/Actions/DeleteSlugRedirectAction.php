<?php

declare(strict_types=1);

namespace App\Features\SlugRedirects\Actions;

use App\Features\SlugRedirects\Models\SlugRedirect;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final class DeleteSlugRedirectAction
{
    use AsAction;

    public function handle(string $redirectId): bool
    {
        if (! Str::isUuid($redirectId)) {
            throw (new ModelNotFoundException)->setModel(SlugRedirect::class, [$redirectId]);
        }

        $slugRedirect = SlugRedirect::query()->findOrFail($redirectId);

        return $this->deleteRecord($slugRedirect);
    }

    public function deleteRecord(SlugRedirect $slugRedirect): bool
    {
        return (bool) $slugRedirect->delete();
    }
}
