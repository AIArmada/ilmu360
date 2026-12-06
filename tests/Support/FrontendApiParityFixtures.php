<?php

declare(strict_types=1);

use AIArmada\Membership\Enums\MemberRole;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Models\User;

function assignInstitutionOwnerForFrontendApi(User $user, Institution $institution): void
{
    addTestMember($institution, $user, MemberRole::Owner);
}

function assignPersonOwnerForFrontendApi(User $user, Person $person): void
{
    addTestMember($person, $user, MemberRole::Owner);
}

function ensureFrontendApiMalaysiaCountryExists(): string
{
    return (string) ensureTestMalaysiaCountry()->getKey();
}
