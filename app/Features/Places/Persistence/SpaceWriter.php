<?php

declare(strict_types=1);

namespace App\Features\Places\Persistence;

use App\Features\Places\Models\Space;

final readonly class SpaceWriter
{
    public function delete(Space $space): ?bool
    {
        return $space->delete();
    }
}
