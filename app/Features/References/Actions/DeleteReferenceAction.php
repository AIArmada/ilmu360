<?php

declare(strict_types=1);

namespace App\Features\References\Actions;

use App\Features\References\Models\Reference;
use RuntimeException;

/**
 * Delete a reference through the owning feature.
 */
final readonly class DeleteReferenceAction
{
    public function handle(Reference $reference): void
    {
        if (! $reference->delete()) {
            throw new RuntimeException('Reference deletion was vetoed.');
        }
    }
}
