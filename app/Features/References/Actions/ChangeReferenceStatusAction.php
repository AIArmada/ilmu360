<?php

declare(strict_types=1);

namespace App\Features\References\Actions;

use App\Features\References\Models\Reference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Apply an explicit reference lifecycle transition.
 */
final readonly class ChangeReferenceStatusAction
{
    public function handle(string $referenceId, string $status): void
    {
        if (! Str::isUuid($referenceId)) {
            throw new RuntimeException('Invalid reference identifier.');
        }

        (new Reference)->getConnection()->transaction(function () use ($referenceId, $status): void {
            $reference = Reference::query()->withoutOwnerScope()->whereKey($referenceId)->lockForUpdate()->first();

            if (! $reference instanceof Model) {
                throw new RuntimeException("Reference [{$referenceId}] was not found.");
            }

            if ((string) $reference->getAttribute('status') === $status) {
                return;
            }

            $now = now();
            $attributes = [
                'status' => $status,
                'last_state_change_at' => $now,
            ];

            if ($status === 'verified') {
                $attributes['verified_at'] = $now;
            }

            if ($status === 'rejected') {
                $attributes['rejected_at'] = $now;
            }

            if (! $reference->forceFill($attributes)->save()) {
                throw new RuntimeException('Reference status update was vetoed.');
            }
        });
    }
}
