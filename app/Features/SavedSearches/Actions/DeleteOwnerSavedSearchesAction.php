<?php

declare(strict_types=1);

namespace App\Features\SavedSearches\Actions;

use AIArmada\CommerceSupport\Features\UserPreferences\Actions\DeleteOwnerSavedSearchesAction as DeleteOwnerSearches;
use App\Features\SavedSearches\Queries\ResolveSavedSearchOwner;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class DeleteOwnerSavedSearchesAction
{
    use AsAction;

    public function __construct(
        private ResolveSavedSearchOwner $owners,
        private DeleteOwnerSearches $writer,
    ) {}

    public function handle(string $ownerType, string $ownerId): void
    {
        if (! Str::isUuid($ownerId)) {
            return;
        }

        $this->writer->execute($this->owners->resolve($ownerType, $ownerId));
    }
}
