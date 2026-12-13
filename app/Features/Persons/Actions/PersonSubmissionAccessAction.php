<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use App\Features\Membership\Api\MembershipDirectory;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Persons\Api\PersonSubmissionAccess;
use App\Features\Persons\Api\PersonSubmissionEligibility;
use App\Features\Persons\Api\PersonSubmissionOptionsCache;
use App\Features\Persons\Models\Person;
use App\Shared\Auth\AccountDirectory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class PersonSubmissionAccessAction implements PersonSubmissionAccess
{
    private const array LOCK_ROLES = ['super_admin', 'admin', 'moderator'];

    public function __construct(
        private MembershipDirectory $memberships,
        private AccountDirectory $accounts,
        private PersonSubmissionOptionsCache $cache,
    ) {}

    public function eligibility(string $personId): PersonSubmissionEligibility
    {
        return $this->eligibilityFor($this->person($personId));
    }

    public function lock(string $personId, string $actorId): void
    {
        $this->ensureGlobalLockPermission($actorId);

        $person = $this->person($personId);
        $eligibility = $this->eligibilityFor($person);

        if (! $eligibility->eligible) {
            throw ValidationException::withMessages([
                'lock_public_submission' => $eligibility->reasons,
            ]);
        }

        if (! $person->forceFill([
            'allow_public_event_submission' => false,
            'public_submission_locked_at' => Carbon::now(),
            'public_submission_locked_by' => $actorId,
        ])->save()) {
            throw new RuntimeException('Person public submission access was not saved.');
        }

        $this->cache->forgetGuestPersonOptions();
    }

    public function unlock(string $personId, string $actorId): void
    {
        $this->ensureGlobalLockPermission($actorId);

        $person = $this->person($personId);

        if (! $person->forceFill([
            'allow_public_event_submission' => true,
        ])->save()) {
            throw new RuntimeException('Person public submission access was not saved.');
        }

        $this->cache->forgetGuestPersonOptions();
    }

    public function reopenIfIneligible(string $personId): bool
    {
        $person = $this->person($personId);

        if ($person->getAttribute('allow_public_event_submission')) {
            return false;
        }

        if ($this->eligibilityFor($person)->eligible) {
            return false;
        }

        if (! $person->forceFill([
            'allow_public_event_submission' => true,
        ])->save()) {
            throw new RuntimeException('Person public submission access was not saved.');
        }

        $this->cache->forgetGuestPersonOptions();

        return true;
    }

    public function syncForAccount(string $accountId): int
    {
        return $this->sweepLocked(Person::query()
            ->whereKey($this->memberships->subjectIdsFor($accountId, MemberSubjectType::Person)));
    }

    public function sweep(): int
    {
        return $this->sweepLocked(Person::query());
    }

    /** @param Builder<Person> $query */
    private function sweepLocked(Builder $query): int
    {
        $reopened = 0;

        $query->where('allow_public_event_submission', false)
            ->with('members')
            ->eachById(function (Person $person) use (&$reopened): void {
                if (! $this->eligibilityFor($person)->eligible && $this->reopenIfIneligible((string) $person->getKey())) {
                    $reopened++;
                }
            }, 100);

        return $reopened;
    }

    private function eligibilityFor(Person $person): PersonSubmissionEligibility
    {
        $person->loadMissing('members');

        $members = $person->getRelation('members');

        if (! $members instanceof Collection || $members->isEmpty()) {
            return PersonSubmissionEligibility::ineligible([
                __('Tiada ahli penceramah yang didaftarkan.'),
            ]);
        }

        $hasOwnerOrAdminMember = false;

        foreach ($members as $member) {
            $role = $member instanceof Model ? $member->getRelationValue('pivot')?->getAttribute('role') : null;
            $hasRole = in_array($role, ['owner', 'admin'], true);

            if (! $hasRole) {
                continue;
            }

            $hasOwnerOrAdminMember = true;

            if ($member->getAttribute('phone_verified_at') !== null) {
                return PersonSubmissionEligibility::eligible();
            }
        }

        if (! $hasOwnerOrAdminMember) {
            return PersonSubmissionEligibility::ineligible([
                __('Tiada ahli penceramah dengan peranan owner/admin.'),
            ]);
        }

        return PersonSubmissionEligibility::ineligible([
            __('Peranan owner/admin memerlukan nombor telefon yang telah disahkan.'),
        ]);
    }

    private function person(string $personId): Person
    {
        $person = Person::query()->find($personId);

        if (! $person instanceof Person) {
            throw new RuntimeException("Person [{$personId}] was not found.");
        }

        return $person;
    }

    /**
     * @throws AuthorizationException
     */
    private function ensureGlobalLockPermission(string $actorId): void
    {
        if (array_intersect($this->accounts->roles($actorId), self::LOCK_ROLES) !== []) {
            return;
        }

        throw new AuthorizationException(__('Anda tidak dibenarkan mengunci penghantaran awam.'));
    }
}
