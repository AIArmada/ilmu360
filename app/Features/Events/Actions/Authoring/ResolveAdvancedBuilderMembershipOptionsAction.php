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
        $institutionIds = $this->authoringSubjectIds($accountId, MemberSubjectType::Institution);
        $personIds = $this->authoringSubjectIds($accountId, MemberSubjectType::Person);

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
     * @return list<string>
     */
    private function authoringSubjectIds(string $accountId, MemberSubjectType $subjectType): array
    {
        $roles = array_values(array_unique([
            MemberRole::Owner->spatieRoleName(),
            MemberRole::Admin->spatieRoleName(),
            MemberRole::Owner->value,
            MemberRole::Admin->value,
        ]));

        $ids = [];

        foreach ($this->memberships->membershipsFor($accountId, $subjectType) as $membership) {
            if (in_array($membership->role, $roles, true)) {
                $ids[] = $membership->subjectId;
            }
        }

        return array_values(array_unique($ids));
    }
}
