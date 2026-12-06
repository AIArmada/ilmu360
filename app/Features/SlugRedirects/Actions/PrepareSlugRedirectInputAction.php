<?php

declare(strict_types=1);

namespace App\Features\SlugRedirects\Actions;

use AIArmada\CommerceSupport\Features\SlugRedirects\Models\SlugRedirect;
use App\Platform\Routing\PublicSlugRegistry;
use App\Platform\Routing\PublicSlugResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class PrepareSlugRedirectInputAction
{
    use AsAction;

    public function __construct(
        private PublicSlugRegistry $publicSlugRegistry,
    ) {}

    /**
     * @return array{target: Model, source_slug: string, source_path: string, destination_slug: string, destination_path: string}
     */
    public function handle(
        ?string $redirectableType,
        ?string $redirectableId,
        ?string $sourceSlug,
        ?string $exceptRedirectId = null,
    ): array {
        $resource = $this->redirectableResource($redirectableType);
        $type = $resource instanceof PublicSlugResource
            ? (new $resource->modelClass)->getMorphClass()
            : null;
        $redirectable = $resource instanceof PublicSlugResource && is_string($redirectableId) && Str::isUuid($redirectableId)
            ? $resource->modelClass::query()->find($redirectableId)
            : null;
        $sourceSlug = $this->normalizeSlug($sourceSlug);
        $errors = [];

        if ($type === null) {
            $errors['redirectable_type'] = 'Select a supported subject type.';
        }

        if (! $redirectable instanceof Model) {
            $errors['redirectable_id'] = 'Select a valid subject.';
        }

        if ($sourceSlug === null) {
            $errors['source_slug'] = 'Enter the old source slug to redirect.';
        } elseif (mb_strlen($sourceSlug) > 255) {
            $errors['source_slug'] = 'The source slug must not exceed 255 characters.';
        }

        $destinationSlug = $redirectable instanceof Model
            ? $this->normalizeSlug($redirectable->getAttribute('slug'))
            : null;
        $destinationPath = $redirectable instanceof Model
            ? $this->publicSlugRegistry->pathForModel($redirectable)
            : null;
        $sourcePath = $resource instanceof PublicSlugResource && $sourceSlug !== null && ! isset($errors['source_slug'])
            ? $resource->pathForSlug($sourceSlug)
            : null;

        if ($redirectable instanceof Model && $destinationSlug === null) {
            $errors['redirectable_id'] = 'The selected subject does not have a current canonical slug.';
        }

        if ($redirectable instanceof Model && $destinationPath === null) {
            $errors['redirectable_id'] = 'The selected subject does not expose a canonical public URL.';
        }

        if ($sourceSlug !== null && $destinationSlug !== null && $sourceSlug === $destinationSlug) {
            $errors['source_slug'] = 'The source slug must differ from the selected subject\'s current canonical slug.';
        }

        if ($sourcePath !== null && $destinationPath !== null && $sourcePath === $destinationPath) {
            $errors['source_slug'] = 'The source slug resolves to the same public path as the destination.';
        }

        if ($sourcePath !== null) {
            $query = SlugRedirect::query()->where('source_path', $sourcePath);

            if ($exceptRedirectId !== null) {
                $query->whereKeyNot($exceptRedirectId);
            }

            if ($query->exists()) {
                $errors['source_slug'] = 'Another redirect already uses this public source path.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if (! $redirectable instanceof Model || $sourceSlug === null || $sourcePath === null || $destinationSlug === null || $destinationPath === null) {
            throw ValidationException::withMessages(['redirectable_id' => 'A valid public subject and source slug are required.']);
        }

        return [
            'target' => $redirectable,
            'source_slug' => $sourceSlug,
            'source_path' => $sourcePath,
            'destination_slug' => $destinationSlug,
            'destination_path' => $destinationPath,
        ];
    }

    private function redirectableResource(?string $type): ?PublicSlugResource
    {
        if (! is_string($type) || trim($type) === '') {
            return null;
        }

        return $this->publicSlugRegistry->resourceForType(trim($type));
    }

    private function normalizeSlug(?string $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $slug = Str::lower(trim($value));

        return $slug !== '' ? $slug : null;
    }
}
