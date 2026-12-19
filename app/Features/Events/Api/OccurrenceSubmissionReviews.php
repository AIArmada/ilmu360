<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

interface OccurrenceSubmissionReviews
{
    public function approve(string $submissionId, string $moderatorType, string $moderatorId, ?string $note = null): void;

    public function reject(string $submissionId, string $moderatorType, string $moderatorId, string $reason, string $note): void;
}
