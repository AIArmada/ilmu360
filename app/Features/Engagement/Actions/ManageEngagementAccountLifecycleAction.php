<?php

declare(strict_types=1);

namespace App\Features\Engagement\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Engagement\Contracts\Followable;
use AIArmada\Engagement\Features\Interactions\Actions\ManageActorEngagementLifecycleAction;
use AIArmada\Engagement\Features\Interactions\Data\ActorInteractionSelection;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;

final readonly class ManageEngagementAccountLifecycleAction
{
    public function __construct(private ManageActorEngagementLifecycleAction $lifecycle) {}

    /** @return array<string, mixed> */
    public function snapshot(string $accountId): array
    {
        return OwnerContext::withOwner(null, fn (): array => $this->lifecycle->snapshot(User::query()->findOrFail($accountId), $this->selection()));
    }

    public function detach(string $accountId): void
    {
        OwnerContext::withOwner(null, fn () => $this->lifecycle->detach(User::query()->findOrFail($accountId), $this->selection()));
    }

    /** @param array<string, mixed> $snapshot */
    public function restore(string $accountId, array $snapshot): void
    {
        if ($snapshot === []) {
            return;
        }

        if (array_diff(array_keys($snapshot), ['follows', 'bookmarks', 'responses', 'collection_items']) !== []) {
            throw new InvalidArgumentException('Invalid engagement snapshot.');
        }

        $rows = [
            'follows' => $this->rows($snapshot['follows'] ?? null),
            'bookmarks' => $this->rows($snapshot['bookmarks'] ?? null),
            'responses' => $this->rows($snapshot['responses'] ?? null),
            'collection_items' => $this->rows($snapshot['collection_items'] ?? null),
        ];

        OwnerContext::withOwner(null, fn () => $this->lifecycle->restore(User::query()->findOrFail($accountId), $this->selection(), $rows));
    }

    /** @return list<array<string, mixed>> */
    private function rows(mixed $rows): array
    {
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new InvalidArgumentException('Invalid engagement snapshot section.');
        }

        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new InvalidArgumentException('Invalid engagement snapshot row.');
            }
        }

        return $rows;
    }

    private function selection(): ActorInteractionSelection
    {
        $followableTypes = [];

        foreach (Relation::morphMap() as $alias => $class) {
            if (is_string($alias) && is_a($class, Followable::class, true)) {
                $followableTypes[] = $alias;
            }
        }

        return new ActorInteractionSelection($followableTypes, ['event'], ['event'], ['going']);
    }
}
