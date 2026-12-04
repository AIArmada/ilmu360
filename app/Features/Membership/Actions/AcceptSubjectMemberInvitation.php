<?php

declare(strict_types=1);

namespace App\Features\Membership\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\AcceptInvitationAction;
use AIArmada\Membership\Drivers\EmailInvitationChannel;
use AIArmada\Membership\Support\LockedMembershipSubject;
use App\Features\Membership\Models\MemberInvitation;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class AcceptSubjectMemberInvitation
{
    use AsAction;

    public function __construct(
        private AcceptInvitationAction $acceptInvitation,
    ) {}

    public function handle(MemberInvitation $invitation, User $invitee, string $token): void
    {
        OwnerContext::withOwner(null, function () use ($invitation, $invitee, $token): void {
            $invitation->getConnection()->transaction(function () use ($invitation, $invitee, $token): void {
                $current = MemberInvitation::query()->whereKey($invitation->getKey())->firstOrFail();
                $subject = $current->subject;

                if (! $subject instanceof Model || ! $subject->exists) {
                    throw ValidationException::withMessages(['subject' => 'The invited subject no longer exists.']);
                }

                LockedMembershipSubject::run($subject, function (LockedMembershipSubject $locked) use ($invitation, $invitee, $token): void {
                    $fresh = MemberInvitation::query()->whereKey($invitation->getKey())->lockForUpdate()->firstOrFail();

                    if ($fresh->getRawOriginal('subject_type') !== $locked->subject()->getMorphClass()
                        || (string) $fresh->subject_id !== (string) $locked->subject()->getKey()
                        || ! $fresh->isValid() || $token === '' || ! $fresh->matchesToken($token)) {
                        throw ValidationException::withMessages(['invitation' => 'This invitation is no longer valid.']);
                    }

                    if ($fresh->role === 'owner') {
                        throw ValidationException::withMessages(['role' => 'Ownership invitations cannot be accepted through the standard flow.']);
                    }

                    $actor = User::query()->whereKey($invitee->getKey())->lockForUpdate()->firstOrFail();

                    if ($fresh->channel === EmailInvitationChannel::CHANNEL && (! $actor->hasVerifiedEmail() || blank($actor->email))) {
                        throw ValidationException::withMessages(['invitation' => 'Invitation recipient identity could not be verified.']);
                    }

                    $this->acceptInvitation->handle($fresh, $actor, $token);
                });
            });
        });
    }
}
