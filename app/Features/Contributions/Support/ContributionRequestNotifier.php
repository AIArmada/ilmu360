<?php

declare(strict_types=1);

namespace App\Features\Contributions\Support;

use App\Features\Contributions\Models\ContributionRequest;

interface ContributionRequestNotifier
{
    public function notifyRequestApproved(ContributionRequest $request): void;

    public function notifyRequestRejected(ContributionRequest $request): void;
}
