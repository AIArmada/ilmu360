<?php

declare(strict_types=1);

it('does not recreate consolidated feature enums or redundant person models', function (): void {
    $root = dirname(__DIR__, 3).'/app/Features';
    $removed = [
        'EventFormat.php',
        'EventVisibility.php',
        'EventAttendanceStatus.php',
        'ReferenceType.php',
        'ReferencePartType.php',
        'NotificationFrequency.php',
        'NotificationPriority.php',
        'PersonName.php',
        'Affiliation.php',
        'SavedSearch.php',
        'SlugRedirect.php',
    ];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $duplicates = [];

    foreach ($files as $file) {
        if (in_array($file->getFilename(), $removed, true)) {
            $duplicates[] = $file->getPathname();
        }
    }

    expect($duplicates)->toBeEmpty();
});

it('keeps extracted domain resources under package ownership', function (): void {
    $root = dirname(__DIR__, 3).'/app/Features';

    foreach ([
        'Engagement' => ['table:bookmarks', 'table:follows', 'table:responses', 'table:bookmark_collection_items', 'table:engagement_bookmarks', 'table:engagement_follows', 'table:engagement_responses', 'table:engagement_bookmark_collection_items'],
        'Moderation' => ['table:moderation_actions'],
        'SavedSearches' => ['table:saved_searches'],
        'SlugRedirects' => ['table:slug_redirects'],
        'Places' => ['table:venue_spaces'],
        'Reports' => ['table:reports'],
        'Identity' => ['table:model_has_roles', 'table:model_has_permissions'],
    ] as $feature => $resources) {
        $manifest = json_decode(file_get_contents($root.'/'.$feature.'/feature.json'), true, 512, JSON_THROW_ON_ERROR);

        expect(array_keys($manifest['owns']))->not->toContain(...$resources)
            ->and($manifest['package_owned'])->toContain(...$resources);
    }
});

it('keeps member share readers and account lifecycle free from raw owner scope bypasses', function (): void {
    $root = dirname(__DIR__, 3).'/app/Features/ShareTracking';
    $files = [
        'Actions/AccountLifecycle/ManageShareTrackingAccountLifecycleAction.php',
        'Actions/GuestClaims/ClaimGuestProfileAction.php',
        'Actions/GuestProfiles/PruneAbandonedGuestProfilesAction.php',
        'EntryPoints/Http/ShareAnalyticsController.php',
        'EntryPoints/Http/ShareRedirectController.php',
        'EntryPoints/Livewire/Pages/DakwahLinkShow.php',
        'Integrations/Auth/AffiliateSignupAttributionSourceResolver.php',
        'Queries/GuestClaimLookup.php',
        'Queries/DatabaseMarkedShareAffiliateIds.php',
        'Queries/ShareMetricReader.php',
        'Services/Analytics/AdminShareAnalyticsService.php',
        'Services/ShareCohortAuthority.php',
        'Services/Analytics/AffiliatesShareTrackingAnalyticsService.php',
        'Services/AffiliatesShareTrackingService.php',
        'Services/CommittedShareSignalProducer.php',
        'Services/ShareProfileScope.php',
        'Services/ShareTrackingAnalyticsService.php',
    ];

    foreach ($files as $file) {
        expect(hasRawShareOwnerScopeBypass(file_get_contents($root.'/'.$file)))->toBeFalse();
    }
});

it('keeps every host Rewards PHP source free from raw owner scope bypasses', function (): void {
    $root = dirname(__DIR__, 3).'/app/Features/Rewards';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $violations = [];

    foreach ($files as $file) {
        if ($file->getExtension() === 'php' && hasRawShareOwnerScopeBypass(file_get_contents($file->getPathname()))) {
            $violations[] = $file->getPathname();
        }
    }

    expect($violations)->toBeEmpty();
});

function hasRawShareOwnerScopeBypass(string $source): bool
{
    return preg_match('/\b(?:withoutOwnerScope|withoutGlobalScopes?|newQueryWithoutScopes?)\s*\(/i', $source) === 1;
}

it('rejects all raw ShareTracking scope bypasses including existence probes', function (string $source, bool $expected): void {
    expect(hasRawShareOwnerScopeBypass($source))->toBe($expected);
})->with([
    ['(new Affiliate)->newQueryWithoutScopes()->whereKey($id)->exists()', true],
    ['(new $modelClass)->newQueryWithoutScopes()->whereKey($id)->exists()', true],
    ['(new Affiliate)->newQueryWithoutScopes()->whereKey($id)->first()', true],
    ['(new Affiliate)->newQueryWithoutScopes()->get()', true],
    ['(new Affiliate)->NEWQUERYWITHOUTSCOPES ()->first()', true],
    ['(new Affiliate)->newQueryWithoutScope(OwnerScope::class)->first()', true],
    ['Affiliate::query()->withoutGlobalScope(OwnerScope::class)->first()', true],
    ['Affiliate::query()->withoutOwnerScope()->first()', true],
    ['Affiliate::query()->forOwner($user)->first()', false],
    ['OwnerContext::withOwner(null, $authorizedReader)', false],
]);

it('registers every Commerce Affiliate and Rewards package table without declaring a host writer', function (): void {
    $root = dirname(__DIR__, 3);

    foreach (['ShareTracking' => 'affiliates', 'Rewards' => 'rewards'] as $feature => $package) {
        $manifest = json_decode(file_get_contents($root.'/app/Features/'.$feature.'/feature.json'), true, 512, JSON_THROW_ON_ERROR);
        $resources = [];
        $paths = glob($root.'/vendor/aiarmada/'.$package.'/src/Features/*/feature.json');
        expect($paths)->not->toBeEmpty();

        foreach ($paths as $path) {
            $packageManifest = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

            foreach (array_keys($packageManifest['owns'] ?? []) as $resource) {
                if (str_starts_with($resource, 'table:')) {
                    $resources[] = $resource;
                }
            }
        }

        sort($resources);
        expect($manifest['package_owned'])->toBe($resources)
            ->and(array_intersect(array_keys($manifest['owns']), $resources))->toBeEmpty();
    }
});

it('inherits canonical event update items and moderation ownership protection', function (): void {
    $updateItems = new ReflectionMethod(App\Features\Events\Models\EventChangeAnnouncement::class, 'items');
    $review = new App\Features\Moderation\Models\ModerationReview;

    expect($updateItems->getDeclaringClass()->getName())->toBe(AIArmada\Events\Features\Changes\Models\EventUpdate::class)
        ->and($review->getFillable())->not->toContain('owner_type', 'owner_id')
        ->and($review->getFillable())->toBe((new AIArmada\Moderation\Models\ModerationAction)->getFillable());
});
