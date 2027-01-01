<?php

namespace App\Features\Membership\EntryPoints\Livewire\Pages;

use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Support\InvitationActorSnapshot;
use AIArmada\Membership\Support\InvitationChannelManager;
use AIArmada\Organizations\Models\Organization;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MembershipInvitations;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Membership\Models\MemberInvitation;
use App\Features\Membership\Services\MemberSubjectResolver;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Models\User;
use App\Platform\Ui\InteractsWithToasts;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use RuntimeException;

#[Layout('layouts.app')]
class ShowInvitation extends Component
{
    use InteractsWithToasts;

    public MemberInvitation $invitation;

    #[Locked]
    public string $acceptanceCapability = '';

    public \Illuminate\Database\Eloquent\Model $subject;

    /** @var array{subject_label: string, redirect_url: string} */
    #[Locked]
    public array $subjectPresentation = [
        'subject_label' => '',
        'redirect_url' => '',
    ];

    #[Locked]
    public string $subjectName = '';

    #[Locked]
    public string $roleLabel = '';

    #[Locked]
    public bool $subjectUnavailable = false;

    public function mount(
        string $token,
    ): void {
        abort_unless(auth()->user() instanceof User, 403);

        $this->invitation = $this->resolveInvitationByToken($token);
        $this->acceptanceCapability = (string) str()->uuid();
        session()->put('membership.invitation.'.$this->acceptanceCapability, [
            'account' => (string) auth()->id(),
            'invitation' => (string) $this->invitation->getKey(),
            'token' => $token,
        ]);

        $subjectType = $this->invitation->subject_type;

        if (! $subjectType instanceof MemberSubjectType) {
            throw new RuntimeException('Invitation subject type is not valid.');
        }

        $role = $this->invitation->role ?? throw new RuntimeException('Invitation role is not valid.');
        $this->roleLabel = MemberRole::fromSpatieRoleName($role)?->label() ?? $role;

        try {
            $this->subject = app(MemberSubjectResolver::class)->resolve($subjectType, (string) $this->invitation->subject_id);
            $this->subjectPresentation = $this->resolveSubjectPresentation($this->subject);
            $this->subjectName = $this->resolveSubjectName($this->subject);
        } catch (ModelNotFoundException) {
            $this->subjectUnavailable = true;
            $this->subjectPresentation = [
                'subject_label' => $this->subjectLabel($subjectType),
                'redirect_url' => route('home'),
            ];
            $this->subjectName = __('Unavailable :subject', [
                'subject' => strtolower($this->subjectPresentation['subject_label']),
            ]);
        }
    }

    #[Computed]
    public function acceptanceError(): ?string
    {
        return $this->resolveAcceptanceError();
    }

    #[Computed]
    public function canAccept(): bool
    {
        return $this->resolveAcceptanceError() === null;
    }

    public function accept(MembershipInvitations $membershipInvitations): void
    {
        /** @var User $user */
        $user = auth()->user();

        $acceptanceError = $this->acceptanceError();

        if ($acceptanceError !== null) {
            $this->errorToast($acceptanceError);

            return;
        }

        try {
            $key = 'membership.invitation.'.$this->acceptanceCapability;
            $capability = session()->get($key);

            if (! is_array($capability) || ($capability['account'] ?? null) !== (string) $user->getKey()
                || ($capability['invitation'] ?? null) !== (string) $this->invitation->getKey()
                || ! is_string($capability['token'] ?? null)) {
                throw ValidationException::withMessages(['invitation' => 'This invitation is no longer valid.']);
            }

            $membershipInvitations->accept((string) $this->invitation->getKey(), (string) $user->getKey(), $capability['token']);
            session()->forget($key);
        } catch (ValidationException $exception) {
            $this->errorToast((string) (collect($exception->errors())->flatten()->first() ?: __('This invitation is no longer valid.')));

            return;
        } catch (RuntimeException) {
            $this->errorToast(__('This invitation is no longer valid.'));

            return;
        }

        session()->flash('success', __('Invitation accepted.'));

        $this->redirect($this->subjectPresentation['redirect_url'], navigate: true);
    }

    public function rendering(object $view): void
    {
        if (method_exists($view, 'title')) {
            $view->title(__('Member Invitation').' - '.config('app.name'));
        }
    }

    private function resolveAcceptanceError(): ?string
    {
        /** @var User $user */
        $user = auth()->user();

        if ($this->invitation->isAccepted()) {
            return __('This invitation has already been accepted.');
        }

        if ($this->invitation->isRevoked()) {
            return __('This invitation has been revoked.');
        }

        if ($this->invitation->isExpired()) {
            return __('This invitation has expired.');
        }

        $subjectType = $this->invitation->subject_type;

        $role = $this->invitation->role === null ? null : MemberRole::fromSpatieRoleName($this->invitation->role);

        if (! $subjectType instanceof MemberSubjectType || ! $role instanceof MemberRole) {
            return __('This invitation is no longer valid.');
        }

        if ($role === MemberRole::Owner) {
            return __('This invitation is no longer valid.');
        }

        if ($this->subjectUnavailable) {
            return __('This invitation is no longer valid.');
        }

        if (! $this->recipientIsVerified($user)) {
            return __('This invitation was sent to :recipient, but your account cannot verify that identity.', [
                'recipient' => (string) $this->invitation->recipient,
            ]);
        }

        return null;
    }

    private function recipientIsVerified(User $user): bool
    {
        return app(InvitationChannelManager::class)->verifyRecipient(
            (string) $this->invitation->channel,
            (string) $this->invitation->recipient,
            InvitationActorSnapshot::fromUser($user),
        );
    }

    private function resolveSubjectName(\Illuminate\Database\Eloquent\Model $subject): string
    {
        return match (true) {
            $subject instanceof Event => $subject->title,
            $subject instanceof Reference => $subject->title,
            $subject instanceof Organization => $subject->name,
            default => (string) ($subject->name ?? ''),
        };
    }

    private function resolveInvitationByToken(string $token): MemberInvitation
    {
        $invitation = MemberInvitation::query()
            ->where('token', MemberInvitation::tokenForStorage($token))
            ->first();

        abort_unless($invitation instanceof MemberInvitation, 404);

        return $invitation;
    }

    /**
     * @return array{subject_label: string, redirect_url: string}
     */
    private function resolveSubjectPresentation(\Illuminate\Database\Eloquent\Model $subject): array
    {
        return [
            'subject_label' => match (true) {
                $subject instanceof Event => __('Event'),
                $subject instanceof Institution => __('Institution'),
                $subject instanceof Person => __('Speaker'),
                $subject instanceof Reference => __('Reference'),
                $subject instanceof Organization => __('Organization'),
                default => '',
            },
            'redirect_url' => match (true) {
                $subject instanceof Event => route('events.show', $subject),
                $subject instanceof Institution => route('institutions.show', $subject),
                $subject instanceof Person => route('persons.show', $subject),
                $subject instanceof Reference => route('references.show', $subject),
                $subject instanceof Organization => app(\App\Platform\Admin\UrusUrl::class)->routeFor(
                    MemberSubjectType::Organization,
                    (string) $subject->getKey(),
                    'organization/'.$subject->getKey(),
                ),
                default => route('home'),
            },
        ];
    }

    private function subjectLabel(MemberSubjectType $subjectType): string
    {
        return match ($subjectType) {
            MemberSubjectType::Institution => __('Institution'),
            MemberSubjectType::Person => __('Speaker'),
            MemberSubjectType::Reference => __('Reference'),
            MemberSubjectType::Event => __('Event'),
            MemberSubjectType::Organization => __('Organization'),
        };
    }
}
