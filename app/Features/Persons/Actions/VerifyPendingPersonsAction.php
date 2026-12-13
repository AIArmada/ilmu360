<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use App\Features\Persons\Models\Person;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class VerifyPendingPersonsAction
{
    /**
     * @param  list<string>  $personIds
     */
    public function handle(array $personIds): void
    {
        $personIds = array_values(array_unique(array_filter($personIds, static fn (mixed $id): bool => Str::isUuid($id))));
        sort($personIds);

        foreach (array_chunk($personIds, 100) as $batch) {
            (new Person)->getConnection()->transaction(function () use ($batch): void {
                $people = Person::query()
                    ->whereKey($batch)
                    ->where('status', 'pending')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($people as $person) {
                    $now = now();
                    if (! $person->forceFill([
                        'status' => 'verified',
                        'verified_at' => $now,
                        'last_state_change_at' => $now,
                    ])->save()) {
                        throw new RuntimeException('Person status was not saved.');
                    }
                }
            });
        }
    }
}
