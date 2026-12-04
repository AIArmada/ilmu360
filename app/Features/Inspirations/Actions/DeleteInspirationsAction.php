<?php

declare(strict_types=1);

namespace App\Features\Inspirations\Actions;

use App\Features\Inspirations\Models\Inspiration;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class DeleteInspirationsAction
{
    use AsAction;

    public function __construct(
        private DeleteInspirationAction $deleteInspiration,
    ) {}

    /**
     * @param  list<string>  $inspirationIds
     */
    public function handle(array $inspirationIds): void
    {
        $inspirationIds = array_values(array_unique(array_filter($inspirationIds, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));

        foreach (array_chunk($inspirationIds, 500) as $batch) {
            Inspiration::query()
                ->whereKey($batch)
                ->eachById(function (Inspiration $inspiration): void {
                    $this->deleteInspiration->handle($inspiration);
                }, 100);
        }
    }
}
