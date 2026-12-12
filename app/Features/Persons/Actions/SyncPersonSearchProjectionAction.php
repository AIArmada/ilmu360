<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use App\Features\Persons\Api\PersonSearchCache;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Support\PersonSearchText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Owns the person_search_terms projection and the persons.searchable_name
 * denormalization.
 */
final readonly class SyncPersonSearchProjectionAction
{
    public function __construct(
        private PersonSearchCache $cache,
    ) {}

    public function sync(Model $person, bool $bustCache = true): void
    {
        $connection = $person->getConnection();

        $connection->transaction(function () use ($person, $connection, $bustCache): void {
            $current = (new Person)->setConnection($connection->getName())->newQuery()
                ->whereKey($person->getKey())->lockForUpdate()->first();

            if (! $current instanceof Person) {
                return;
            }

            $text = PersonSearchText::searchableText($current);
            $current->newQuery()->whereKey($current->getKey())->update(['searchable_name' => $text]);

            $this->syncTerms($current, $text);

            if ($bustCache) {
                $this->bustPublicSearchCache();
            }
        });
    }

    public function purge(Model|string $person, bool $bustCache = true): void
    {
        $personId = $person instanceof Model ? (string) $person->getKey() : $person;

        DB::table('person_search_terms')
            ->where('person_id', $personId)
            ->delete();

        if ($bustCache) {
            $this->bustPublicSearchCache();
        }
    }

    public function reindexAll(int $chunkSize = 100): int
    {
        $processed = 0;

        Person::query()
            ->with(['names', 'titleAssignments.title.category'])
            ->select(['id', 'name', 'middle_name', 'family_name'])
            ->chunkById(max(1, $chunkSize), function ($persons) use (&$processed): void {
                foreach ($persons as $person) {
                    if (! $person instanceof Model) {
                        continue;
                    }

                    $this->sync($person, false);
                    $processed++;
                }
            });

        $this->bustPublicSearchCache();

        return $processed;
    }

    public function bustPublicSearchCache(): void
    {
        $this->cache->bumpPublicSearchVersion();
    }

    private function syncTerms(Model $person, string $text): void
    {
        $connection = $person->getConnection();
        $connection->table('person_search_terms')
            ->where('person_id', $person->getKey())
            ->delete();

        $terms = PersonSearchText::terms($text);

        if ($terms === []) {
            return;
        }

        $connection->table('person_search_terms')->insert(
            collect($terms)
                ->map(static fn (string $term): array => [
                    'id' => (string) Str::uuid(),
                    'person_id' => (string) $person->getKey(),
                    'term' => $term,
                ])
                ->all()
        );
    }
}
