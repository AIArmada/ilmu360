<?php

declare(strict_types=1);

namespace App\Features\Membership\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\ApproveMembershipApplicationAction as PackageApproveMembershipApplicationAction;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Membership\Api\MembershipApplicationFormRules;
use App\Models\User;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Approve a pending membership application under the global owner scope.
 *
 * The package ApproveMembershipApplicationAction remains the canonical
 * membership_applications lifecycle writer; this action owns the app-side
 * owner-context and identifier resolution around it.
 */
final readonly class ApproveMembershipApplicationAction
{
    use AsAction;

    public function __construct(
        private PackageApproveMembershipApplicationAction $approveApplication,
    ) {}

    public function handle(
        string $applicationId,
        string $reviewerAccountId,
        string $grantedRole,
        ?string $note = null,
    ): Model {
        if (! Str::isUuid($applicationId) || ! Str::isUuid($reviewerAccountId)) {
            throw ValidationException::withMessages(['application' => 'Invalid application or reviewer identifier.']);
        }

        if ($note !== null && mb_strlen($note) > 2000) {
            throw ValidationException::withMessages(['reviewer_note' => 'The reviewer note must not exceed 2000 characters.']);
        }

        return OwnerContext::withOwner(null, function () use ($applicationId, $grantedRole, $note, $reviewerAccountId): Model {
            $application = $this->applicationClass()::query()->findOrFail($applicationId);
            if (! array_key_exists($grantedRole, MembershipApplicationFormRules::roleOptions($application->subjectType()))) {
                throw new InvalidArgumentException('Unsupported membership application approval role.');
            }

            $reviewer = $this->accountClass()::query()->findOrFail($reviewerAccountId);

            if (! $reviewer instanceof User || ! $reviewer->globalRoles()->whereIn('name', ['super_admin', 'admin', 'moderator'])->exists()) {
                throw new AuthorizationException('This action is unauthorized.');
            }

            $role = MemberRole::from($grantedRole);
            if ($role === MemberRole::Owner) {
                $this->approveApplication->approveInitialOwner($application, $reviewer, $note);
            } else {
                $this->approveApplication->handle($application, $reviewer, $role, $note);
            }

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
