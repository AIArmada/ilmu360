<?php

declare(strict_types=1);

namespace App\Features\SlugRedirects\Actions;

use AIArmada\CommerceSupport\Features\SlugRedirects\Actions\DeleteSlugRedirectAction as DeleteRedirect;
use AIArmada\CommerceSupport\Features\SlugRedirects\Models\SlugRedirect;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class DeleteSlugRedirectAction
{
    use AsAction;

    public function __construct(private DeleteRedirect $writer) {}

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
        return $this->writer->execute((string) $slugRedirect->getKey());
    }
}
