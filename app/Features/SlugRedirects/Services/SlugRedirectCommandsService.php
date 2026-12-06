<?php

declare(strict_types=1);

namespace App\Features\SlugRedirects\Services;

use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Features\SlugRedirects\Actions\MarkSlugRedirectUsedAction;
use AIArmada\CommerceSupport\Features\SlugRedirects\Actions\PurgeSlugRedirectsAction;
use App\Features\SlugRedirects\Actions\RecordSlugRedirectAction;
use App\Features\SlugRedirects\Api\SlugRedirectCommands;
use Illuminate\Support\Str;

final readonly class SlugRedirectCommandsService implements SlugRedirectCommands
{
    public function __construct(
        private RecordSlugRedirectAction $recordSlugRedirectAction,
        private PurgeSlugRedirectsAction $purgeSlugRedirectsAction,
        private MarkSlugRedirectUsedAction $markSlugRedirectUsedAction,
    ) {}

    public function record(string $redirectableType, string $redirectableId, string $currentSlug, ?string $previousSlug): bool
    {
        return $this->recordSlugRedirectAction->handle(
            $redirectableType,
            $redirectableId,
            $currentSlug,
            $previousSlug,
        );
    }

    public function purge(string $redirectableType, string $redirectableId): void
    {
        if (Str::isUuid($redirectableId) && $redirectableType !== '') {
            $this->purgeSlugRedirectsAction->execute(new RecordReference($redirectableType, $redirectableId));
        }
    }

    public function markUsed(string $redirectId): void
    {
        $this->markSlugRedirectUsedAction->execute($redirectId);
    }
}
