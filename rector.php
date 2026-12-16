<?php

declare(strict_types=1);

use Pest\Rector\Set\PestSetList;
use Rector\Config\RectorConfig;
use Rector\Php86\Rector\Class_\ConstructorReadonlyAssignToDefaultRector;
use RectorLaravel\Rector\Class_\FillablePropertyToFillableAttributeRector;
use RectorLaravel\Rector\Class_\HiddenPropertyToHiddenAttributeRector;
use RectorLaravel\Rector\Class_\NewEloquentBuilderMethodToUseEloquentBuilderAttributeRector;
use RectorLaravel\Rector\Class_\NewFactoryMethodToUseFactoryAttributeRector;
use RectorLaravel\Rector\Class_\TablePropertyToTableAttributeRector;
use RectorLaravel\Rector\Class_\WithoutIncrementingPropertyToWithoutIncrementingAttributeRector;
use RectorLaravel\Set\LaravelSetList;

return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/app',
        __DIR__.'/bootstrap',
        __DIR__.'/config',
        __DIR__.'/database',
        __DIR__.'/routes',
        __DIR__.'/tests',
    ])
    ->withSkip([
        __DIR__.'/bootstrap/cache',
        __DIR__.'/storage',
        __DIR__.'/vendor',
        __DIR__.'/node_modules',
        // Keep literal model table/fillable declarations: the ownership
        // scanner and project conventions depend on explicit $table values.
        TablePropertyToTableAttributeRector::class,
        FillablePropertyToFillableAttributeRector::class,
        HiddenPropertyToHiddenAttributeRector::class,
        WithoutIncrementingPropertyToWithoutIncrementingAttributeRector::class,
        ConstructorReadonlyAssignToDefaultRector::class => [
            __DIR__.'/app/Platform/Search/ReconcileSearchIndexJob.php',
        ],
        NewEloquentBuilderMethodToUseEloquentBuilderAttributeRector::class => [
            __DIR__.'/app/Features/Events/Models/Event.php',
        ],
        NewFactoryMethodToUseFactoryAttributeRector::class => [
            __DIR__.'/app/Features/Events/Models/Event.php',
            __DIR__.'/app/Features/Events/Models/EventChangeAnnouncement.php',
            __DIR__.'/app/Features/Events/Models/EventSubmission.php',
            __DIR__.'/app/Features/Events/Models/Series.php',
            __DIR__.'/app/Features/Membership/Models/MembershipApplication.php',
            __DIR__.'/app/Features/Moderation/Models/ModerationReview.php',
            __DIR__.'/app/Features/Persons/Models/Person.php',
            __DIR__.'/app/Features/Places/Models/Venue.php',
            __DIR__.'/app/Features/References/Models/Reference.php',
            __DIR__.'/app/Features/Registration/Models/EventCheckin.php',
            __DIR__.'/app/Features/Registration/Models/Registration.php',
            __DIR__.'/app/Features/Reports/Models/Report.php',
            __DIR__.'/app/Features/SavedSearches/Models/SavedSearch.php',
        ],
    ])
    ->withBootstrapFiles([
        __DIR__.'/vendor/autoload.php',
        __DIR__.'/bootstrap/app.php',
    ])
    ->withParallel(timeoutSeconds: 600)
    ->withSets([
        LaravelSetList::LARAVEL_130,
        PestSetList::CODING_STYLE,
    ])
    ->withPreparedSets(codeQuality: true, deadCode: true)
    ->withPhpSets();
