<?php

declare(strict_types=1);

namespace App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource\Pages;

use AIArmada\Membership\Enums\MemberRole;
use App\Features\Identity\Api\AccountAdministration;
use App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource;
use App\Features\Membership\Api\AccountMembershipDirectory;
use App\Features\Membership\Api\MembershipDirectory;
use App\Features\Membership\Api\MemberSubjectType;
use App\Models\User;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditUser extends EditRecord
{
    #[\Override]
    protected static string $resource = UserResource::class;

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
     * @return list<array{subject_type: string, subject_id: string, title: string, current_role: string}>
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
                ];
            }
        }

        return $managers;
    }

    private function userRecord(): User
    {
        /** @var User $user */
        $user = $this->getRecord();

        return $user;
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
