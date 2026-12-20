<?php

declare(strict_types=1);

namespace App\Features\Events\Api\Filament;

interface AdminEventsRelationManager
{
    /**
     * @return class-string<\Filament\Resources\RelationManagers\RelationManager>
     */
    public function relationManager(): string;
}
