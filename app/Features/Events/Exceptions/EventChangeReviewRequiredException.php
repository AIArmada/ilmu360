<?php

declare(strict_types=1);

namespace App\Features\Events\Exceptions;

use App\Features\Events\Api\Data\EventChangeAssessment;
use RuntimeException;

final class EventChangeReviewRequiredException extends RuntimeException
{
    public function __construct(
        public readonly EventChangeAssessment $assessment,
        ?string $message = null,
    ) {
        $reason = $assessment->rules[0]['reason'] ?? $assessment->decision->label();

        parent::__construct($message ?? sprintf('%s: %s', $assessment->decision->label(), $reason));
    }
}
