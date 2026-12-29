<?php

declare(strict_types=1);

namespace App\Platform\Admin\Filament\RelationManagers;

use AIArmada\FilamentEvents\RelationManagers\EventsRelationManager as PackageEventsRelationManager;
use App\Platform\Admin\AdminResourceLink;

class EventRecordsRelationManager extends PackageEventsRelationManager
{
    public static function getRelatedResource(): ?string
    {
        return AdminResourceLink::forMorphAlias('event');
    }
}
