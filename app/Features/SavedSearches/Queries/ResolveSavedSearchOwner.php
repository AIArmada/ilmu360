<?php

declare(strict_types=1);

namespace App\Features\SavedSearches\Queries;

use App\Models\User;
use App\Shared\Auth\AccountDirectory;
use App\Shared\Auth\UserMorphType;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

final readonly class ResolveSavedSearchOwner
{
    public function __construct(
        private AccountDirectory $accounts,
        private UserMorphType $userMorphType,
    ) {}

    public function resolve(string $ownerType, string $ownerId): Model & Authenticatable
    {
        $owner = $ownerType === $this->userMorphType->morphClass() && Str::isUuid($ownerId)
            ? $this->accounts->resolveNotifiable($ownerId)
            : null;

        if (! $owner instanceof Model || ! $owner->exists || $owner->getMorphClass() !== $ownerType) {
            throw (new ModelNotFoundException)->setModel(User::class, [$ownerId]);
        }

        return $owner;
    }
}
