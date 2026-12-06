<?php

declare(strict_types=1);

namespace App\Features\SlugRedirects\Actions;

use AIArmada\CommerceSupport\Features\SlugRedirects\Actions\SaveSlugRedirectAction;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class CreateSlugRedirectAction
{
    use AsAction;

    public function __construct(
        private PrepareSlugRedirectInputAction $prepareSlugRedirectInputAction,
        private SaveSlugRedirectAction $writer,
    ) {}

    public function handle(?string $redirectableType, ?string $redirectableId, ?string $sourceSlug): string
    {
        $input = $this->prepareSlugRedirectInputAction->handle($redirectableType, $redirectableId, $sourceSlug);

        try {
            $redirect = $this->writer->execute(
                $input['target'],
                $input['source_slug'],
                $input['source_path'],
                $input['destination_slug'],
                $input['destination_path'],
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['source_slug' => $exception->getMessage()]);
        }

        return (string) $redirect->getKey();
    }
}
