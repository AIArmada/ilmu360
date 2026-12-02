<?php

declare(strict_types=1);

namespace App\Platform\Search;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Laravel\Scout\Traits\ConfiguresJobOptions;

final class ReconcileSearchIndexJob implements ShouldQueue
{
    use ConfiguresJobOptions;
    use Queueable;

    /** @var class-string<Event|Institution|Person|Reference> */
    private readonly string $modelClass;

    /** @var list<string> */
    private readonly array $ids;

    private readonly ?string $connectionName;

    /** @param Collection<int, Model> $models */
    public function __construct(Collection $models)
    {
        $model = $models->first();

        if (! $model instanceof Event && ! $model instanceof Institution
            && ! $model instanceof Person && ! $model instanceof Reference) {
            throw new InvalidArgumentException('Unsupported public search index model.');
        }

        $this->modelClass = $model::class;
        $this->connectionName = $model->getConnectionName();
        $this->ids = array_values(array_unique($models->map(static fn (Model $item): string => (string) $item->getKey())->all()));
        $this->configureJob();
        $this->afterCommit();
    }

    public function targets(Model $model): bool
    {
        return $model::class === $this->modelClass
            && in_array((string) $model->getKey(), $this->ids, true);
    }

    public function handle(): void
    {
        OwnerContext::withOwner(null, function (): void {
            $class = $this->modelClass;
            $prototype = new $class;
            $prototype->setConnection($this->connectionName);

            foreach ($this->ids as $id) {
                $key = 'scout:reconcile:'.hash('sha256', $prototype->getConnection()->getName().'|'.$class.'|'.$id);

                Cache::lock($key, 300)->block(5, function () use ($prototype, $id): void {
                    $record = $prototype->newQueryForRestoration($id)->useWritePdo()->first();

                    if ($record !== null && $record->shouldBeSearchable()) {
                        $record->searchableSync();

                        return;
                    }

                    $tombstone = $prototype->newInstance();
                    $tombstone->setConnection($this->connectionName);
                    $tombstone->forceFill([$tombstone->getScoutKeyName() => $id]);
                    $tombstone->unsearchableSync();
                });
            }
        });
    }
}
