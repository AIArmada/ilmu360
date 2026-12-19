<?php

declare(strict_types=1);

return [
    'review_lock_block_seconds' => (int) env('MODERATION_REVIEW_LOCK_BLOCK_SECONDS', 10),
];
