<?php

declare(strict_types=1);

namespace App\Features\Engagement\Actions;

use AIArmada\Engagement\Features\Interactions\Models\Bookmark;

final readonly class SaveEventResult
{
    public function __construct(
        public ?Bookmark $bookmark,
        public bool $created,
    ) {}
}
