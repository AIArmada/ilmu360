<?php

declare(strict_types=1);

namespace App\Features\Places\Services;

use AIArmada\Events\Features\Venues\Actions\ManageVenueSpaceAction;
use App\Features\Places\Actions\Spaces\SaveSpaceAction;
use App\Features\Places\Api\SpaceWorkflow;
use App\Features\Places\Models\Space;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

final readonly class SpaceWorkflowService implements SpaceWorkflow
{
    public function __construct(
        private SaveSpaceAction $saveSpace,
        private ManageVenueSpaceAction $manageVenueSpace,
    ) {}

    public function saveFromAdmin(array $payload, string $actorId, ?string $spaceId = null): string
    {
        $actor = $this->resolveActor($actorId);
        $space = $spaceId !== null ? Space::query()->findOrFail($spaceId) : null;

        return (string) $this->saveSpace->handle($actor, $payload, $space)->getKey();
    }

    public function delete(array $spaceIds, string $actorId): int
    {
        return $this->manageVenueSpace->deleteMany($spaceIds, $this->resolveActor($actorId));
    }

    private function resolveActor(string $actorId): User
    {
        if (! Str::isUuid($actorId)) {
            throw new AuthorizationException;
        }

        $actor = User::query()->find($actorId);

        if (! $actor instanceof User) {
            throw new AuthorizationException;
        }

        return $actor;
    }
}
