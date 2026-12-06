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
        'EntryPoints/Http/ShareAnalyticsController.php',
        'EntryPoints/Livewire/Pages/DakwahLinkShow.php',
        'Queries/GuestClaimLookup.php',
        'Services/Analytics/AffiliatesShareTrackingAnalyticsService.php',
        'Services/ShareProfileScope.php',
        'Services/ShareTrackingAnalyticsService.php',
    ];

    foreach ($files as $file) {
        $source = file_get_contents($root.'/'.$file);

        if ($file === 'Actions/AccountLifecycle/ManageShareTrackingAccountLifecycleAction.php') {
            $source = str_replace([
                '(new Affiliate)->newQueryWithoutScopes()->whereKey($id)->exists()',
                '(new $modelClass)->newQueryWithoutScopes()->whereKey($id)->exists()',
            ], '', $source);
        }

        expect($source)
            ->not->toMatch('/\\b(?:withoutOwnerScope|withoutGlobalScopes?|newQueryWithoutScopes)\\s*\\(/');
    }
});

it('inherits canonical event update items and moderation ownership protection', function (): void {
    $updateItems = new ReflectionMethod(App\Features\Events\Models\EventChangeAnnouncement::class, 'items');
    $review = new App\Features\Moderation\Models\ModerationReview;

    expect($updateItems->getDeclaringClass()->getName())->toBe(AIArmada\Events\Features\Changes\Models\EventUpdate::class)
        ->and($review->getFillable())->not->toContain('owner_type', 'owner_id')
        ->and($review->getFillable())->toBe((new AIArmada\Moderation\Models\ModerationAction)->getFillable());
});
