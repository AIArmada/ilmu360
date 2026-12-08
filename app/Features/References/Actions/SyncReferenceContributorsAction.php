<?php

declare(strict_types=1);

namespace App\Features\References\Actions;

use AIArmada\References\Actions\SyncReferenceContributors;
use AIArmada\References\Enums\ReferenceContributorRole;
use AIArmada\References\Models\Reference;
use AIArmada\References\Models\ReferenceContributor;
use App\Features\References\Actions\Projection\InvalidateReferenceContributorDiscoveryAction;
use App\Features\References\Support\ReferencePayload;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Replace the author links stored in reference_contributors.
 *
 * Authors are an unordered set owned by the root work; editions and parts
 * inherit them and must never keep their own links.
 */
final readonly class SyncReferenceContributorsAction
{
    public function __construct(private InvalidateReferenceContributorDiscoveryAction $effects) {}
    /**
     * @param  mixed  $authorIds  List of person UUIDs; explicit null clears the set.
     */
    public function sync(Model $reference, mixed $authorIds): void
    {
        if (! ReferencePayload::isRoot($reference)) {
            return;
        }

        if ($authorIds !== null && ! is_array($authorIds)) {
            throw ValidationException::withMessages(['author_ids' => __('The authors must be a list.')]);
        }

        $normalized = [];

        foreach ($authorIds ?? [] as $index => $authorId) {
            if (! is_string($authorId)) {
                throw ValidationException::withMessages(["author_ids.{$index}" => __('The selected author is invalid.')]);
            }

            $value = trim($authorId);

            if ($value === '') {
                continue;
            }

            if (! Str::isUuid($value)) {
                throw ValidationException::withMessages(["author_ids.{$index}" => __('The selected author is invalid.')]);
            }

            $normalized[strtolower($value)] = true;
        }

        if (! $reference instanceof Reference) {
            throw new \InvalidArgumentException('A package reference is required.');
        }

        $personClass = MorphModelResolver::resolve('person');

        $reference->getConnection()->transaction(function () use ($reference, $personClass, $normalized): void {
            $canonical = (new Reference)->setConnection($reference->getConnectionName())
                ->newQuery()->whereKey($reference->getKey())->lockForUpdate()->firstOrFail();

            $before = $canonical->contributorsForRole(ReferenceContributorRole::Author)
                ->orderBy('id')->get(['id', 'contributor_type', 'contributor_id'])
                ->toArray();

            app(SyncReferenceContributors::class)->handle(
                $canonical,
                ReferenceContributorRole::Author,
                (new $personClass)->getMorphClass(),
                array_keys($normalized),
            );

            $after = $canonical->contributorsForRole(ReferenceContributorRole::Author)
                ->orderBy('id')->get(['id', 'contributor_type', 'contributor_id'])
                ->toArray();

            if ($before === $after) {
                return;
            }

            $this->effects->handle();
            $referenceId = (string) $canonical->getKey();
            $reference->getConnection()->afterCommit(static function () use ($referenceId): void {
                app(SyncReferenceSearchIndexAction::class)->reindexFamily($referenceId);
            });
        });

        $reference->unsetRelation('authorLinks');
        $reference->unsetRelation('authors');
    }

    public function clear(Model $reference): void
    {
        $this->sync($reference, []);

        $reference->unsetRelation('authorLinks');
        $reference->unsetRelation('authors');
    }

    /**
     * @return list<string>
     */
    public function authorIds(Model $reference): array
    {
        return array_values(ReferenceContributor::query()
            ->where('reference_id', (string) $reference->getKey())
            ->where('role', ReferenceContributorRole::Author->value)
            ->pluck('contributor_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }
}
