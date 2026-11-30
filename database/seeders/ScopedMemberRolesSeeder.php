<?php

declare(strict_types=1);

namespace Database\Seeders;

use AIArmada\Membership\Actions\SyncMembershipRolesAction;
use Illuminate\Database\Seeder;

class ScopedMemberRolesSeeder extends Seeder
{
    public function run(): void
    {
        app(SyncMembershipRolesAction::class)->syncAll();
    }
}
