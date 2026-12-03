<?php

use AIArmada\Authz\Facades\Authz;
use AIArmada\Authz\Features\Authorization\Models\AuthzScope;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Membership\Api\MembershipCommands;
use App\Features\Membership\Services\MemberRoleCatalog;
use App\Features\Persons\Models\Person;
use App\Models\User;
use Illuminate\Support\Facades\DB;

it('assigns and reads membership roles through persisted managed scope identities', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $person = Person::factory()->create();

    addTestMember($institution, $user, MemberRole::Editor);
    addTestMember($person, $user, MemberRole::Viewer);

    $institutionScope = AuthzScope::query()->whereMorphedTo('scopeable', $institution)->sole();
    $personScope = AuthzScope::query()->whereMorphedTo('scopeable', $person)->sole();
    $teamKey = (string) config('permission.column_names.team_foreign_key');
    $modelKey = (string) config('permission.column_names.model_morph_key');
    $rolesTable = (string) config('permission.table_names.model_has_roles');

    expect($institutionScope->getKey())->not->toBe($institution->getKey())
        ->and($personScope->getKey())->not->toBe($person->getKey())
        ->and($institutionScope->getKey())->not->toBe($personScope->getKey())
        ->and(DB::table($rolesTable)->where($modelKey, $user->getKey())->whereIn($teamKey, [$institution->getKey(), $person->getKey()])->count())->toBe(0);

    $catalog = app(MemberRoleCatalog::class);

    expect($catalog->roleNamesFor($user, MemberSubjectType::Institution))->toBe(['editor'])
        ->and($catalog->roleNamesFor($user, MemberSubjectType::Person))->toBe(['viewer'])
        ->and(getPermissionsTeamId())->toBeNull();

    app(MembershipCommands::class)->removeMember(MemberSubjectType::Institution, (string) $institution->getKey(), (string) $user->getKey());

    expect(Authz::withScope($institutionScope, fn (): array => $user->getRoleNames()->all(), $user))->toBe([])
        ->and($catalog->roleNamesFor($user, MemberSubjectType::Person))->toBe(['viewer'])
        ->and(getPermissionsTeamId())->toBeNull();
});
