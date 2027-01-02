<?php

declare(strict_types=1);

namespace App\Platform\Admin\Filament\RelationManagers;

use AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers\MembersRelationManager;
use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Queries\MembershipMembersQuery;
use AIArmada\Membership\Support\LockedMembershipSubject;
use App\Models\User;
use App\Platform\Admin\AdminResourceLink;
use App\Shared\Submission\PublicSubmissionUiEvents;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

abstract class SubjectMembersRelationManager extends MembersRelationManager
{
    protected static function authorizeSubject(Model $subject): void
    {
        Gate::forUser(Filament::auth()->user())->authorize('manageMembers', $subject);
    }

    protected function allowsDirectAddition(): bool
    {
        return true;
    }

    protected function findEligibleUserByEmail(Model $subject, string $normalizedEmail): ?Model
    {
        return User::query()->whereRaw('lower(email) = ?', [$normalizedEmail])->first();
    }

    protected function runMutation(\Closure $mutation, string $message = 'Unable to complete the membership operation. Refresh and try again.'): void
    {
        parent::runMutation($mutation, $message);

        app(\App\Platform\Admin\Filament\UrusTenantContext::class)->clearMemo();
    }

    public function table(Table $table): Table
    {
        $table = parent::table($table);

        $table->getColumn('name')?->url(fn (Model $record): ?string => $record instanceof User && Gate::forUser(Filament::auth()->user())->allows('update', $record)
            ? AdminResourceLink::toSlug('authz/users', 'edit', (string) $record->getKey())
            : null);

        $table->headerActions([
            ...$table->getHeaderActions(),
            Action::make('assignInitialOwner')
                ->label('Assign initial owner')
                ->authorize(fn (): bool => $this->canAssignInitialOwner())
                ->visible(fn (): bool => $this->canAssignInitialOwner())
                ->form([TextInput::make('email')->email()->required()])
                ->requiresConfirmation()
                ->action(function (array $data): void {
                    $subject = $this->authorizedSubject();
                    abort_unless($this->canAssignInitialOwner(), 403);
                    $email = $data['email'] ?? null;
                    abort_unless(is_string($email) && mb_trim($email) !== '', 422);
                    $member = $this->findEligibleUserByEmail($subject, mb_strtolower(mb_trim($email)));
                    abort_unless($member instanceof Model, 422);

                    LockedMembershipSubject::run($subject, function (LockedMembershipSubject $locked) use ($member): void {
                        static::authorizeSubject($locked->subject());
                        abort_if($this->hasOwner($locked->subject()), 422);
                        $this->runMutation(fn () => app(AddMemberAction::class)->bootstrapOwner($locked, $member));
                    });
                }),
        ]);

        foreach ([...$table->getHeaderActions(), ...$table->getRecordActions()] as $action) {
            if ($action instanceof Action) {
                $action->after(fn () => $this->dispatch(PublicSubmissionUiEvents::REFRESH_TOGGLE)->to($this->getPageClass()));
            }
        }

        return $table;
    }

    private function canAssignInitialOwner(): bool
    {
        $actor = Filament::auth()->user();

        return $actor instanceof User
            && $actor->hasAnyGlobalRole(['super_admin'])
            && $this->canMutate()
            && ! $this->hasOwner($this->getOwnerRecord());
    }

    private function hasOwner(Model $subject): bool
    {
        return app(MembershipMembersQuery::class)->relation($subject)
            ->wherePivot('role', MemberRole::Owner->spatieRoleName())
            ->exists();
    }
}
