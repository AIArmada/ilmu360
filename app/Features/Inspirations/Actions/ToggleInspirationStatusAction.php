<?php

declare(strict_types=1);

namespace App\Features\Inspirations\Actions;

use App\Features\Inspirations\Models\Inspiration;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class ToggleInspirationStatusAction
{
    use AsAction;

    public function handle(Inspiration $inspiration): void
    {
        $this->handleMany([$inspiration]);
    }

    /** @param iterable<Inspiration> $inspirations */
    public function handleMany(iterable $inspirations): void
    {
        $seen = [];

        foreach ($inspirations as $inspiration) {
            $id = (string) $inspiration->getKey();

            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;

            DB::transaction(function () use ($id): void {
                $current = Inspiration::query()->whereKey($id)->lockForUpdate()->first();

                if ($current === null || ! $current->update([
                    'status' => (string) $current->status === 'active' ? 'inactive' : 'active',
                ])) {
                    throw new RuntimeException('Inspiration status was not persisted.');
                }
            });
        }
    }
}
