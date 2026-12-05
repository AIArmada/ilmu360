<?php

declare(strict_types=1);

namespace App\Features\Membership\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\ApplyForMembershipAction;
use AIArmada\Membership\Exceptions\AlreadyMemberException;
use AIArmada\Membership\Exceptions\PendingApplicationExistsException;
use AIArmada\Membership\Exceptions\PendingInvitationConflictException;
use App\Features\Membership\Api\MemberSubjectType;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class SubmitMembershipApplicationAction
{
    use AsAction;

    public function __construct(
        private ApplyForMembershipAction $applyForMembershipAction,
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     */
    public function handle(
        MemberSubjectType $subjectType,
        string $subjectId,
        string $accountId,
        string $justification,
        array $meta = [],
    ): Model {
        if (! Str::isUuid($subjectId) || ! Str::isUuid($accountId)) {
            throw ValidationException::withMessages(['application' => 'Invalid subject or applicant identifier.']);
        }

        try {
            return OwnerContext::withOwner(null, function () use ($accountId, $justification, $meta, $subjectId, $subjectType): Model {
                $submittedApplication = $this->applyForMembershipAction->handle(
                    $this->subject($subjectType, $subjectId),
                    $this->account($accountId),
                    $justification,
                    $meta,
                );

                return $this->applicationClass()::query()->whereKey($submittedApplication->getKey())->firstOrFail();
            });
        } catch (AlreadyMemberException $exception) {
            throw new RuntimeException('membership_application_already_member', previous: $exception);
        } catch (PendingApplicationExistsException $exception) {
            throw new RuntimeException('membership_application_duplicate_pending', previous: $exception);
        } catch (PendingInvitationConflictException $exception) {
            throw new RuntimeException('membership_application_pending_invitation', previous: $exception);
        }
    }

    private function subject(MemberSubjectType $subjectType, string $subjectId): Model
    {
        $modelClass = MorphModelResolver::resolve($subjectType->value);

        return $modelClass::query()->findOrFail($subjectId);
    }

    private function account(string $accountId): Model
    {
        $modelClass = MorphModelResolver::resolve('user');

        return $modelClass::query()->findOrFail($accountId);
    }

    /**
     * @return class-string<Model>
     */
    private function applicationClass(): string
    {
        return MorphModelResolver::resolve('membership_application');
    }
}
