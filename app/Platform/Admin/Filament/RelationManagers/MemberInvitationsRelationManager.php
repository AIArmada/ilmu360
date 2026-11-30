<?php

declare(strict_types=1);

namespace App\Platform\Admin\Filament\RelationManagers;

use AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers\InvitationsRelationManager;
use App\Features\Membership\Api\MemberInvitationAccess;
use App\Features\Membership\Api\MemberSubjectType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;

abstract class MemberInvitationsRelationManager extends InvitationsRelationManager
{
    #[\Override]
    protected static string $relationship = 'memberInvitations';

    protected static function authorizeSubject(Model $subject): void
    {
        $user = Filament::auth()->user();
        $type = MemberSubjectType::tryFrom($subject->getMorphClass());

        abort_unless(
            $user instanceof User
            && $type instanceof MemberSubjectType
            && app(MemberInvitationAccess::class)->canInvite($user, $type, (string) $subject->getKey()),
            403,
        );
    }
}
