<?php

declare(strict_types=1);

namespace App\Features\Reports\Policies;

use App\Features\Feedback\Api\FeedbackActor;
use App\Features\Reports\Models\Report;
use App\Shared\Auth\AccountActor;

class ReportPolicy
{
    public function viewAny(AccountActor $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']);
    }

    public function view(AccountActor $user, Report $report): bool
    {
        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return $report->reporter_type === $user->actorType() && $report->reporter_id === $user->actorId();
    }

    public function create(?FeedbackActor $user): bool
    {
        return $user instanceof FeedbackActor
            && ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']) || $user->canSubmitDirectoryFeedback());
    }

    public function update(AccountActor $user, Report $report): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']);
    }

    public function resolve(AccountActor $user, Report $report): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']);
    }

    public function delete(AccountActor $user, Report $report): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function deleteAny(AccountActor $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }
}
