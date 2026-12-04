<?php

declare(strict_types=1);

namespace App\Features\References\Actions;

use App\Features\References\Models\Reference;
use App\Features\References\Support\ReferencePayload;
use Illuminate\Database\Eloquent\Model;

/**
 * Keep reference hierarchy, slugs and search identities consistent after a
 * record-kind, parent or bibliographic change.
 */
final readonly class SyncReferenceHierarchyAction
{
    public function __construct(
        private GenerateReferenceSlugAction $generateReferenceSlug,
        private SyncReferenceSearchIndexAction $syncSearchIndex,
    ) {}

    /**
     * @param  list<string>  $changedAttributes
     */
    public function handle(Model $reference, array $changedAttributes = []): void
    {
        $hierarchyChanged = array_intersect([
            'parent_id',
            'record_kind',
            'edition_number',
            'edition_label',
            'publisher',
            'year',
            'reference_parts',
        ], $changedAttributes) !== [];

        $structureChanged = array_intersect(['record_kind', 'parent_id'], $changedAttributes) !== [];

        if ($structureChanged && ! ReferencePayload::isRoot($reference)) {
            if ($reference->relationLoaded('authors')) {
                $reference->unsetRelation('authors');
            }

            $this->syncSearchIndex->syncRecord($reference);
        }

        if (! $hierarchyChanged) {
            return;
        }

        $this->generateReferenceSlug->syncReferenceSlug($reference);

        $children = Reference::query()->withoutOwnerScope()
            ->where('parent_id', (string) $reference->getKey())
            ->orderBy('title')
            ->orderBy('id')
            ->with('parentReference.parentReference')
            ->lazy(100);

        foreach ($children as $child) {
            if (! $child instanceof Model) {
                continue;
            }

            $this->generateReferenceSlug->syncReferenceSlug($child);
            $this->syncSearchIndex->syncRecord($child);
        }
    }
}
