<?php

namespace App\Features\Membership\Models;

use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Models\MembershipInvitation as PackageMembershipInvitation;
use App\Features\Membership\Api\MemberSubjectType;
use App\Models\User;
use App\Platform\Auditing\AuditsModelChanges;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property MemberSubjectType|null $subject_type
 * @property string|null $role
 * @property string|null $subject_id
 * @property string|null $channel
 * @property string|null $recipient
 * @property string|null $token
 * @property InvitationStatus $status
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $expired_at
 * @property CarbonImmutable|null $accepted_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $last_state_change_at
 */
class MemberInvitation extends PackageMembershipInvitation implements Auditable
{
    #[\Override]
    protected $table = 'membership_invitations';

    use AuditsModelChanges;

    protected static bool $ownerScopeEnabled = false;

    #[\Override]
    protected function casts(): array
    {
        return [
            ...parent::casts(),
            'subject_type' => MemberSubjectType::class,
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }
}
