<?php

declare(strict_types=1);

namespace App\Features\Membership\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\RejectMembershipApplicationAction as PackageRejectMembershipApplicationAction;
use App\Platform\Models\MorphModelResolver;
use App\Shared\Auth\AccountActor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Reject a pending membership application under the global owner scope.
 *
 * The package RejectMembershipApplicationAction remains the canonical
 * membership_applications lifecycle writer; this action owns the app-side
 * owner-context and identifier resolution around it.
 */
final readonly class RejectMembershipApplicationAction
{
    use AsAction;

    public function __construct(
        private PackageRejectMembershipApplicationAction $rejectApplication,
    ) {}

    public function handle(
        string $applicationId,
        string $reviewerAccountId,
        ?string $note = null,
    ): Model {
        if (! Str::isUuid($applicationId) || ! Str::isUuid($reviewerAccountId)) {
            throw ValidationException::withMessages(['application' => 'Invalid application or reviewer identifier.']);
        }

        if ($note !== null && mb_strlen($note) > 2000) {
            throw ValidationException::withMessages(['reviewer_note' => 'The reviewer note must not exceed 2000 characters.']);
        }

        return OwnerContext::withOwner(null, function () use ($applicationId, $note, $reviewerAccountId): Model {
            $application = $this->applicationClass()::query()->findOrFail($applicationId);
            $reviewer = $this->accountClass()::query()->findOrFail($reviewerAccountId);

            if (! $reviewer instanceof AccountActor || ! $reviewer->hasApplicationAdminAccess() || ! $reviewer->hasAnyRole(['super_admin', 'admin', 'moderator'])) {
                throw new AuthorizationException('This action is unauthorized.');
            }

            $this->rejectApplication->handle($application, $reviewer, $note);

            return $this->applicationClass()::query()->findOrFail($applicationId);
        });
    }

    /**
     * @return class-string<\App\Features\Membership\Models\MembershipApplication>
     */
    private function applicationClass(): string
    {
        return MorphModelResolver::resolve('membership_application');
    }

    /**
     * @return class-string<Model>
     */
    private function accountClass(): string
    {
        return MorphModelResolver::resolve('user');
    }
}
