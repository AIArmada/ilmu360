<?php

declare(strict_types=1);

namespace App\Features\Feedback\Api;

use App\Shared\Auth\AccountActor;

interface FeedbackActor extends AccountActor
{
    public function canSubmitAppFeedback(): bool;

    public function canSubmitDirectoryFeedback(): bool;

    public function directoryFeedbackBanMessage(): string;
}
