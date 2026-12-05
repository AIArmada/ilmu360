<?php

declare(strict_types=1);

namespace App\Features\Membership\Integrations;

use AIArmada\Membership\Contracts\InvitationChannel;
use AIArmada\Membership\Data\InvitationDeliveryData;
use AIArmada\Membership\Drivers\EmailInvitationChannel;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Membership\Models\MemberInvitation;
use App\Features\Membership\Notifications\MemberInvitationNotification;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\AnonymousNotifiable;
use RuntimeException;

final readonly class AppEmailInvitationChannel implements InvitationChannel
{
    public function __construct(
        private EmailInvitationChannel $email,
        private Dispatcher $notifications,
    ) {}

    public function channel(): string
    {
        return $this->email->channel();
    }

    public function label(): string
    {
        return $this->email->label();
    }

    public function normalize(string $identifier): string
    {
        return $this->email->normalize($identifier);
    }

    public function deliver(InvitationDeliveryData $delivery): void
    {
        $invitation = MemberInvitation::query()->findOrFail($delivery->invitationId);
        $subject = $invitation->subject;
        $inviter = $invitation->inviter;
        $role = MemberRole::fromSpatieRoleName($delivery->role);

        if (! $subject instanceof Model || ! $inviter instanceof Model || ! $role instanceof MemberRole
            || ! $invitation->isValid() || ! $invitation->matchesToken($delivery->token)
            || $invitation->recipient !== $delivery->recipient
            || (string) $subject->getKey() !== $delivery->subjectId
            || $subject->getMorphClass() !== $delivery->subjectType) {
            throw new RuntimeException('Invitation delivery no longer matches the stored invitation.');
        }

        $notifiable = new AnonymousNotifiable;
        $notifiable->route('mail', $delivery->recipient);

        $this->notifications->send($notifiable, new MemberInvitationNotification(
            inviterName: (string) ($inviter->getAttribute('name') ?? ''),
            subjectLabel: $delivery->subjectType,
            subjectName: (string) ($subject->getAttribute('name') ?? $subject->getAttribute('title') ?? ''),
            roleLabel: $role->label(),
            invitedEmail: $delivery->recipient,
            acceptUrl: route('member-invitations.show', ['token' => $delivery->token]),
            expiresAt: $delivery->expiresAt,
        ));
    }
}
