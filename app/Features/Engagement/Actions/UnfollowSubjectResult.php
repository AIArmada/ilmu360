<?php

declare(strict_types=1);

namespace App\Features\Engagement\Actions;

final readonly class UnfollowSubjectResult
{
    public function __construct(
        public bool $removed,
    ) {}
}
