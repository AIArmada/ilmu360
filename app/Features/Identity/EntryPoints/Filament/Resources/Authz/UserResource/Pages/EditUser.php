<?php

declare(strict_types=1);

namespace App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource\Pages;

use AIArmada\Membership\Enums\MemberRole;
use App\Features\Identity\Api\AccountAdministration;
use App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource;
use App\Features\Membership\Api\AccountMembershipDirectory;
use App\Features\Membership\Api\MembershipCommands;
use App\Features\Membership\Api\MemberSubjectRecord;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Persons\Api\PersonMemberRoleChanges;
use App\Models\User;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class EditUser extends EditRecord
{
    #[\Override]
    protected static string $resource = UserResource::class;

    /** @var array<string, string> */
    public array $protectedRoleSelections = [];

    #[\Override]
    public function mount(int|string $record): void
    {
        parent::mount($record);

        $this->reloadUserRecord();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    #[\Override]
    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['roles'], $data['permissions']);

        return $data;
    }

    /**
     * Verification timestamps are deliberately excluded from User::$fillable.
     * This authorized admin surface may still change them, but only through an
     * explicit force fill after the ordinary user attributes are persisted.
     *
     * @param  array<string, mixed>  $data
     */
    #[\Override]
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (! $record instanceof User) {
            throw new \RuntimeException('Expected Filament record to be a User instance.');
        }

        abort_unless(UserResource::canEdit($record), 403);

        $verificationData = $this->verificationData($data);
        unset($data['email_verified_at'], $data['phone_verified_at']);

        $accountId = (string) $record->getKey();

        app(AccountAdministration::class)->update($accountId, [...$data, ...$verificationData]);

        return User::query()->findOrFail($accountId);
    }

    /**
     * @return list<array{
     *     subject_type: string,
     *     title: string,
     *     current_role: string,
     *     membership_count: int,
     *     membership_labels: list<string>,
     *     options: array<string, string>,
     *     selection: string
     * }>
     */
    public function protectedScopedRoleManagers(): array
    {
        $user = $this->userRecord();

        return array_values(collect(MemberSubjectType::cases())
            ->map(function (MemberSubjectType $subjectType) use ($user): ?array {
                $pivotRole = $this->pivotRoleSlug($user, $subjectType);

                if ($pivotRole === null || $pivotRole !== MemberRole::Owner->value) {
                    return null;
                }

                $membershipLabels = $this->membershipsFor($subjectType);
                $currentRoleLabel = MemberRole::tryFrom($pivotRole)?->label() ?? Str::headline($pivotRole);

                return [
                    'subject_type' => $subjectType->value,
                    'title' => Str::headline($subjectType->value).' Ownership',
                    'current_role' => $currentRoleLabel,
                    'membership_count' => count($membershipLabels),
                    'membership_labels' => $membershipLabels,
                    'options' => ['' => 'No scoped role'] + $this->roleOptionsFor(),
                    'selection' => $this->protectedRoleSelections[$subjectType->value] ?? '',
                ];
            })
            ->filter()
            ->all());
    }

    public function applyProtectedScopedRole(string $subjectTypeValue): void
    {
        abort_unless(UserResource::canEdit($this->userRecord()), 403);

        $subjectType = MemberSubjectType::tryFrom($subjectTypeValue);

        abort_if(! ($subjectType instanceof MemberSubjectType), 404);

        $user = $this->userRecord();
        $pivotRole = $this->pivotRoleSlug($user, $subjectType);

        if ($pivotRole === null || $pivotRole !== MemberRole::Owner->value) {
            Notification::make()
                ->title('No protected scoped role is currently assigned for this membership type.')
                ->danger()
                ->send();

            return;
        }

        $selectedRoleId = $this->protectedRoleSelections[$subjectType->value] ?? '';

        $role = $selectedRoleId !== '' ? MemberRole::tryFrom($selectedRoleId) : null;

        if ($role !== null) {
            $subject = $this->firstResolvedSubject($subjectType, $user);

            if ($subject instanceof MemberSubjectRecord) {
                $subjectId = $subject->id;
                $accountId = (string) $user->getKey();

                if ($subjectType === MemberSubjectType::Person) {
                    app(PersonMemberRoleChanges::class)->change($subjectId, $accountId, $role->value);
                } else {
                    app(MembershipCommands::class)->changeMemberRole(
                        $subjectType,
                        $subjectId,
                        $accountId,
                        $role->value,
                    );
                }
            }
        }

        $this->reloadUserRecord();

        Notification::make()
            ->title(Str::headline($subjectType->value).' protected role updated.')
            ->success()
            ->send();
    }

    private function userRecord(): User
    {
        /** @var User $user */
        $user = $this->getRecord();

        return $user;
    }

    /**
     * @return array<string, string>
     */
    private function roleOptionsFor(): array
    {
        return collect(MemberRole::cases())
            ->mapWithKeys(fn (MemberRole $r): array => [$r->value => $r->label()])
            ->all();
    }

    /**
     * @return list<string>
     */
    private function membershipsFor(MemberSubjectType $subjectType): array
    {
        $user = $this->userRecord();
        $summary = app(AccountMembershipDirectory::class);

        return array_map(
            static fn (MemberSubjectRecord $subject): string => $subject->name,
            $summary->subjects(
                (string) $user->getKey(),
                $subjectType,
                $subjectType === MemberSubjectType::Event ? 'title' : null,
                $subjectType === MemberSubjectType::Event ? 'asc' : null,
            ),
        );
    }

    private function reloadUserRecord(): void
    {
        /** @var User $freshUser */
        $freshUser = User::query()->findOrFail($this->userRecord()->getKey());

        $this->record = $freshUser;

        foreach (MemberSubjectType::cases() as $subjectType) {
            $pivotSlug = $this->pivotRoleSlug($freshUser, $subjectType);
            $this->protectedRoleSelections[$subjectType->value] = $pivotSlug ?? '';
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function verificationData(array $data): array
    {
        return array_intersect_key($data, array_flip([
            'email_verified_at',
            'phone_verified_at',
        ]));
    }

    private function pivotRoleSlug(User $user, MemberSubjectType $subjectType): ?string
    {
        $subjectType = MemberSubjectType::from($subjectType->value);
        $records = app(AccountMembershipDirectory::class)->memberships((string) $user->getKey(), $subjectType);
        $record = $records[0] ?? null;
        $role = $record?->role;

        return $role !== null && $role !== '' ? $role : null;
    }

    private function firstResolvedSubject(MemberSubjectType $subjectType, User $user): ?MemberSubjectRecord
    {
        $subjects = app(AccountMembershipDirectory::class)->subjects(
            (string) $user->getKey(),
            $subjectType,
            $subjectType === MemberSubjectType::Event ? 'title' : null,
            $subjectType === MemberSubjectType::Event ? 'asc' : null,
        );

        return $subjects[0] ?? null;
    }
}
