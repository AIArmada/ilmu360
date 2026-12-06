<?php

declare(strict_types=1);

namespace App\Features\SavedSearches\Actions;

use AIArmada\CommerceSupport\Features\UserPreferences\Actions\RestoreOwnerSavedSearchesAction;
use App\Features\SavedSearches\Queries\ResolveSavedSearchOwner;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class RestoreSavedSearchesAction
{
    use AsAction;

    public function __construct(
        private ResolveSavedSearchOwner $owners,
        private RestoreOwnerSavedSearchesAction $writer,
    ) {}

    /** @param list<array<string, mixed>> $records */
    public function handle(string $ownerType, string $ownerId, array $records): void
    {
        if (! Str::isUuid($ownerId)) {
            return;
        }

        $this->writer->execute($this->owners->resolve($ownerType, $ownerId), $records);
    }
}
