<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use App\Features\Persons\Models\Person;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Apply an explicit person status transition for review workflows.
 */
final readonly class ChangePersonStatusAction
{
    private const array STATUSES = ['pending', 'verified', 'rejected', 'inactive'];

    public function handle(string $personId, string $status): void
    {
        if (! in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException("Unknown person status [{$status}].");
        }

        if (! Str::isUuid($personId)) {
            throw new InvalidArgumentException('Invalid person identifier.');
        }

        (new Person)->getConnection()->transaction(function () use ($personId, $status): void {
            $person = Person::query()->whereKey($personId)->lockForUpdate()->first();

            if (! $person instanceof Model) {
                throw new InvalidArgumentException("Person [{$personId}] was not found.");
            }

            if ((string) $person->getAttribute('status') === $status) {
                return;
            }

            $now = now();

            if (! $person->forceFill([
                'status' => $status,
                'verified_at' => $status === 'verified' ? $now : $person->getAttribute('verified_at'),
                'rejected_at' => $status === 'rejected' ? $now : $person->getAttribute('rejected_at'),
                'last_state_change_at' => $now,
            ])->save()) {
                throw new RuntimeException('Person status was not saved.');
            }
        });
    }
}
