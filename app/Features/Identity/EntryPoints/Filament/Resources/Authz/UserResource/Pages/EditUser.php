<?php

declare(strict_types=1);

namespace App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource\Pages;

use AIArmada\Membership\Enums\MemberRole;
use App\Features\Identity\Api\AccountAdministration;
use App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource;
use App\Features\Membership\Api\AccountMembershipDirectory;
use App\Features\Membership\Api\MembershipCommands;
use App\Features\Membership\Api\MembershipDirectory;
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

    /** @var array<string, array<string, string>> */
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
     * @return list<array{subject_type: string, subject_id: string, title: string, current_role: string, options: array<string, string>}>
     */
    public function protectedScopedRoleManagers(): array
    {
        $accountId = (string) $this->userRecord()->getKey();
        $directory = app(MembershipDirectory::class);
        $managers = [];

        foreach (MemberSubjectType::cases() as $type) {
            $owned = array_fill_keys($directory->subjectIdsFor($accountId, $type, MemberRole::Owner->value), true);

            if ($owned === []) {
                continue;
            }

            foreach (app(AccountMembershipDirectory::class)->subjects($accountId, $type) as $subject) {
                if (! isset($owned[$subject->id])) {
                    continue;
                }

                $managers[] = [
                    'subject_type' => $type->value,
                    'subject_id' => $subject->id,
                    'title' => $subject->name,
                    'current_role' => MemberRole::Owner->label(),
                    'options' => ['' => 'Select replacement role'] + $this->roleOptionsFor(),
                ];
            }
        }

        return $managers;
    }

    public function applyProtectedScopedRole(string $subjectTypeValue, string $subjectId): void
    {
        $this->reloadUserRecord();
        $user = $this->userRecord();
        abort_unless(UserResource::canEdit($user), 403);

        $subjectType = MemberSubjectType::tryFrom($subjectTypeValue);
        abort_unless($subjectType instanceof MemberSubjectType && Str::isUuid($subjectId), 404);

        $accountId = (string) $user->getKey();
        $role = MemberRole::tryFrom($this->protectedRoleSelections[$subjectTypeValue][$subjectId] ?? '');

        if ($role === null || $role === MemberRole::Owner || ! app(MembershipDirectory::class)->hasRole($accountId, $subjectType, $subjectId, MemberRole::Owner->value)) {
            Notification::make()->title('Select a different role for an owned subject.')->danger()->send();

            return;
        }

        if ($subjectType === MemberSubjectType::Person) {
            app(PersonMemberRoleChanges::class)->change($subjectId, $accountId, $role->value);
        } else {
            app(MembershipCommands::class)->changeMemberRole($subjectType, $subjectId, $accountId, $role->value);
        }

        unset($this->protectedRoleSelections[$subjectTypeValue][$subjectId]);
        $this->reloadUserRecord();
        Notification::make()->title('Protected role updated.')->success()->send();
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
            ->reject(fn (MemberRole $r): bool => $r === MemberRole::Owner)
            ->mapWithKeys(fn (MemberRole $r): array => [$r->value => $r->label()])
            ->all();
    }

    private function reloadUserRecord(): void
    {
        /** @var User $freshUser */
        $freshUser = User::query()->findOrFail($this->userRecord()->getKey());

        $this->record = $freshUser;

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
}
