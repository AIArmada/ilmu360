<?php

declare(strict_types=1);

namespace App\Features\Engagement\Actions;

use AIArmada\Engagement\Features\Interactions\Models\Follow;

final readonly class FollowSubjectResult
{
    public function __construct(
        public Follow $follow,
        public bool $created,
    ) {}
}
