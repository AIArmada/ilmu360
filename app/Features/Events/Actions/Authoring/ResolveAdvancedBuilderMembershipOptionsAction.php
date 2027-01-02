<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Authoring;

use AIArmada\Membership\Enums\MemberRole;
use App\Features\Events\Api\AdvancedBuilderMembershipOptions;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Membership\Api\MembershipDirectory;
use App\Features\Membership\Api\MemberSubjectType;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\Model;

final readonly class ResolveAdvancedBuilderMembershipOptionsAction implements AdvancedBuilderMembershipOptions
{
    public function __construct(private MembershipDirectory $memberships) {}

    public function forAccount(string $accountId): array
    {
        $institutionIds = $this->authoringSubjectIds($accountId, MemberSubjectType::Institution, [
            MemberRole::Owner,
            MemberRole::Admin,
            MemberRole::Editor,
        ]);
        $personIds = $this->authoringSubjectIds($accountId, MemberSubjectType::Person, [
            MemberRole::Owner,
            MemberRole::Admin,
        ]);

        return [
            'institution_options' => $institutionIds === []
                ? []
                : MorphModelResolver::resolve('institution')::query()
                    ->whereKey($institutionIds)
                    ->whereIn('status', InstitutionStatus::publiclyVisibleValues())
                    ->orderBy('name')
                    ->with('names')
                    ->get(['institutions.id', 'institutions.name'])
                    ->mapWithKeys(static fn (Model $institution): array => [
                        (string) $institution->getKey() => (string) $institution->getAttribute('display_name'),
                    ])
                    ->all(),
            'person_options' => $personIds === []
                ? []
                : MorphModelResolver::resolve('person')::query()
                    ->whereKey($personIds)
                    ->whereIn('status', ['verified', 'pending'])
                    ->orderBy('name')
                    ->pluck('persons.name', 'persons.id')
                    ->all(),
        ];
    }

    /**
     * @param  list<MemberRole>  $roles
     * @return list<string>
     */
    private function authoringSubjectIds(string $accountId, MemberSubjectType $subjectType, array $roles): array
    {
        $roleNames = array_values(array_unique(array_merge(
            array_map(static fn (MemberRole $role): string => $role->spatieRoleName(), $roles),
            array_map(static fn (MemberRole $role): string => $role->value, $roles),
        )));

        $ids = [];

        foreach ($this->memberships->membershipsFor($accountId, $subjectType) as $membership) {
            if (in_array($membership->role, $roleNames, true)) {
                $ids[] = $membership->subjectId;
            }
        }

        return array_values(array_unique($ids));
    }
}
