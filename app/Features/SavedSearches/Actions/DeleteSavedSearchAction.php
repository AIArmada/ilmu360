<?php

declare(strict_types=1);

namespace App\Features\SavedSearches\Actions;

use AIArmada\CommerceSupport\Features\UserPreferences\Actions\DeleteSavedSearch;
use AIArmada\CommerceSupport\Features\UserPreferences\Models\SavedSearch;
use App\Features\SavedSearches\Queries\ResolveSavedSearchOwner;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class DeleteSavedSearchAction
{
    use AsAction;

    public function __construct(
        private ResolveSavedSearchOwner $owners,
        private DeleteSavedSearch $writer,
    ) {}

    public function handle(SavedSearch $savedSearch): void
    {
        if (! $this->writer->execute($this->owners->resolve($savedSearch->user_type, $savedSearch->user_id), (string) $savedSearch->getKey())) {
            throw new RuntimeException('Saved search deletion failed.');
        }
    }
}
