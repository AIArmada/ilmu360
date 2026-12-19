<?php

declare(strict_types=1);

namespace App\Features\DonationChannels\Api\Filament;

use Filament\Schemas\Schema;
use Filament\Tables\Table;

interface DonationChannelAdminComponents
{
    public function configureForm(Schema $schema, bool $withOwnerSection = true): Schema;

    public function configureTable(Table $table, bool $showOwnerColumn = true): Table;
}
