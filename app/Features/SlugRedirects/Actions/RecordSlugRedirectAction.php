<?php

declare(strict_types=1);

namespace App\Features\SlugRedirects\Actions;

use AIArmada\CommerceSupport\Features\SlugRedirects\Actions\RecordSlugRedirectAction as RecordRedirect;
use App\Platform\Routing\PublicSlugRegistry;
use App\Platform\Routing\PublicSlugResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class RecordSlugRedirectAction
{
    use AsAction;

    public function __construct(
        private PublicSlugRegistry $publicSlugRegistry,
        private RecordRedirect $writer,
    ) {}

    public function handle(string $redirectableType, string $redirectableId, string $currentSlug, ?string $previousSlug): bool
    {
        $resource = $this->publicSlugRegistry->resourceForType($redirectableType);
        $currentSlug = $this->normalizeSlug($currentSlug);

        if (! $resource instanceof PublicSlugResource || ! Str::isUuid($redirectableId) || $currentSlug === null || mb_strlen($currentSlug) > 255) {
            return false;
        }

        $target = $resource->modelClass::query()->find($redirectableId);

        if (! $target instanceof Model || $target->getMorphClass() !== $redirectableType) {
            return false;
        }

        $previousSlug = $this->normalizeSlug($previousSlug);

        if ($previousSlug !== null && (mb_strlen($previousSlug) > 255 || $previousSlug === $currentSlug)) {
            $previousSlug = null;
        }

        return $this->writer->execute(
            $target,
            $currentSlug,
            $resource->pathForSlug($currentSlug),
            $previousSlug,
            $previousSlug !== null ? $resource->pathForSlug($previousSlug) : null,
            $resource->requiresVisitedSource,
        );
    }

    private function normalizeSlug(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
