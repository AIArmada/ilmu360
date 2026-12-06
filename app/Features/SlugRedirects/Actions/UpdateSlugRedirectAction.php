<?php

declare(strict_types=1);

namespace App\Features\SlugRedirects\Actions;

use AIArmada\CommerceSupport\Features\SlugRedirects\Actions\SaveSlugRedirectAction;
use AIArmada\CommerceSupport\Features\SlugRedirects\Models\SlugRedirect;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class UpdateSlugRedirectAction
{
    use AsAction;

    public function __construct(
        private PrepareSlugRedirectInputAction $prepareSlugRedirectInputAction,
        private SaveSlugRedirectAction $writer,
    ) {}

    public function handle(string $redirectId, ?string $redirectableType, ?string $redirectableId, ?string $sourceSlug): void
    {
        if (! Str::isUuid($redirectId)) {
            throw (new ModelNotFoundException)->setModel(SlugRedirect::class, [$redirectId]);
        }

        $input = $this->prepareSlugRedirectInputAction->handle($redirectableType, $redirectableId, $sourceSlug, $redirectId);

        try {
            $this->writer->execute(
                $input['target'],
                $input['source_slug'],
                $input['source_path'],
                $input['destination_slug'],
                $input['destination_path'],
                $redirectId,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['source_slug' => $exception->getMessage()]);
        }
    }
}
