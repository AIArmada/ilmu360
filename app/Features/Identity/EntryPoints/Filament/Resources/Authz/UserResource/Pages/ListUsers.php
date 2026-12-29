<?php

declare(strict_types=1);

namespace App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource\Pages;

use AIArmada\FilamentAuthz\Resources\UserResource\Pages\ListUsers as PackageListUsers;
use App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource;

class ListUsers extends PackageListUsers
{
    #[\Override]
    protected static string $resource = UserResource::class;
}
