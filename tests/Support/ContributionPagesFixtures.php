<?php

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Models\User;

function assignInstitutionOwner(User $user, Institution $institution): void
{
    withGlobalOwnerContext(fn (): null => addTestMember($institution, $user, MemberRole::Owner));
}

function assignPersonOwner(User $user, Person $person): void
{
    withGlobalOwnerContext(fn (): null => addTestMember($person, $user, MemberRole::Owner));
}

function giveContributionPagesInstitutionMapsPlace(Institution $institution, string $placeId = 'place_pages_existing'): void
{
    $address = $institution->primaryAddress();

    if (! $address instanceof Address) {
        return;
    }

    $address->forceFill([
        'google_place_id' => $placeId,
        'google_maps_url' => 'https://www.google.com/maps/search/?api=1&query_place_id='.$placeId,
    ])->save();
}
