<?php

declare(strict_types=1);

use App\Features\Events\Extensions\EventMemberSubjectReader;
use App\Features\Institutions\Extensions\InstitutionMemberSubjectReader;
use App\Features\Organizations\Extensions\OrganizationDonationOwnerCountry;
use App\Features\Organizations\Extensions\OrganizationMemberSubjectReader;
use App\Features\Persons\Extensions\PersonMemberSubjectReader;
use App\Features\References\Extensions\ReferenceMemberSubjectReader;
use App\Platform\ExtensionRegistry;
use Tests\TestCase;

pest()->extend(TestCase::class);

it('registers all feature service providers through native Laravel composition', function (): void {
    $providers = glob(base_path('app/Features/*/FeatureServiceProvider.php'));
    expect($providers)->toHaveCount(28);

    $loaded = app()->getLoadedProviders();

    foreach ($providers as $path) {
        $provider = 'App\\Features\\'.basename(dirname($path)).'\\FeatureServiceProvider';
        expect($loaded[$provider] ?? false)->toBeTrue();
    }
});

it('preserves runtime extension slots and their registration order', function (): void {
    $registry = app(ExtensionRegistry::class);

    expect($registry->slots())->toBe(['donation-channel.owner-country', 'membership.subject-records'])
        ->and($registry->classesFor('donation-channel.owner-country'))->toBe([OrganizationDonationOwnerCountry::class])
        ->and($registry->classesFor('membership.subject-records'))->toBe([
            EventMemberSubjectReader::class,
            InstitutionMemberSubjectReader::class,
            OrganizationMemberSubjectReader::class,
            PersonMemberSubjectReader::class,
            ReferenceMemberSubjectReader::class,
        ]);
});
