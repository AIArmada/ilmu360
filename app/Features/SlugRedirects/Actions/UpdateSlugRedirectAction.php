<?php

declare(strict_types=1);

namespace App\Features\SlugRedirects\Actions;

use App\Features\SlugRedirects\Models\SlugRedirect;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class UpdateSlugRedirectAction
{
    use AsAction;

    public function __construct(
        private PrepareSlugRedirectInputAction $prepareSlugRedirectInputAction,
    ) {}

    public function handle(
        string $redirectId,
        ?string $redirectableType,
        ?string $redirectableId,
        ?string $sourceSlug
    ): void {
        if (! Str::isUuid($redirectId)) {
            throw (new ModelNotFoundException)->setModel(SlugRedirect::class, [$redirectId]);
        }

        $slugRedirect = SlugRedirect::query()->findOrFail($redirectId);
        $input = $this->prepareSlugRedirectInputAction->handle(
            $redirectableType,
            $redirectableId,
            $sourceSlug,
            $redirectId,
        );

        $slugRedirect->update($input);
    }
}
