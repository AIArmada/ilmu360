<?php

declare(strict_types=1);

namespace App\Features\Moderation\Persistence;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Moderation\Actions\DeleteModerationActionsForActionableAction;
use AIArmada\Moderation\Actions\ManageModerationActorLifecycleAction;
use AIArmada\Moderation\Actions\RecordModerationAction as PackageRecordModerationAction;
use AIArmada\Moderation\Enums\ModerationActionType;
use App\Features\Moderation\Api\ModerationActionHistory;
use App\Features\Moderation\Api\RecordedModerationAction;
use App\Features\Moderation\Api\RecordModerationAction;
use App\Features\Moderation\Models\ModerationReview;
use App\Models\User;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ModerationActionStore implements ModerationActionHistory, RecordModerationAction
{
    public function __construct(
        private PackageRecordModerationAction $writer,
        private ManageModerationActorLifecycleAction $lifecycle,
        private DeleteModerationActionsForActionableAction $delete,
    ) {}

    public function record(array $attributes): RecordedModerationAction
    {
        return OwnerContext::withOwner(null, function () use ($attributes): RecordedModerationAction {
            $target = $this->resolve($attributes['actionable_type'], $attributes['actionable_id']);
            $actorType = $attributes['actioned_by_type'];
            $actorId = $attributes['actioned_by_id'];

            if (($actorType === null) !== ($actorId === null)) {
                throw new InvalidArgumentException('A complete moderation actor identity is required.');
            }

            $actor = $actorType !== null && $actorId !== null ? $this->resolve($actorType, $actorId) : null;
            $record = $this->writer->execute(
                $target,
                ModerationActionType::from($attributes['type']),
                $attributes['reason'] ?? '',
                $actor,
                $attributes['metadata'] ?? null,
                $attributes['notes'],
                ModerationReview::class,
            );

            return new RecordedModerationAction(id: (string) $record->getKey(), notes: $record->notes);
        });
    }

    public function idsForAccount(string $accountId): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        $ids = [];

        OwnerContext::withOwner(null, function () use ($accountId, &$ids): void {
            $this->lifecycle->snapshotForActor(
                User::query()->findOrFail($accountId),
                static function (array $actionIds) use (&$ids): void {
                    foreach ($actionIds as $actionId) {
                        $ids[] = $actionId;
                    }
                },
            );
        });

        return $ids;
    }

    public function detachAccount(string $accountId): void
    {
        if (! Str::isUuid($accountId)) {
            return;
        }

        OwnerContext::withOwner(null, fn () => $this->lifecycle->detachActor(User::query()->findOrFail($accountId)));
    }

    public function restoreAccount(string $accountId, array $actionIds): void
    {
        if (! Str::isUuid($accountId)) {
            return;
        }

        OwnerContext::withOwner(null, fn () => $this->lifecycle->restoreActor(User::query()->findOrFail($accountId), $actionIds));
    }

    public function deleteForActionable(string $actionableType, string $actionableId): void
    {
        if (! Str::isUuid($actionableId)) {
            return;
        }

        OwnerContext::withOwner(null, fn () => $this->delete->execute($this->resolve($actionableType, $actionableId), ModerationReview::class));
    }

    private function resolve(string $type, string $id): Model
    {
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('Invalid moderation record identity.');
        }

        $class = MorphModelResolver::resolve($type);
        $record = $class::query()->findOrFail($id);

        if ($record->getMorphClass() !== $type) {
            throw new InvalidArgumentException('Invalid moderation record type.');
        }

        return $record;
    }
}
