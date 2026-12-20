<?php

declare(strict_types=1);

namespace Database\Seeders;

use AIArmada\Authz\Features\Authorization\Models\Role;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            'super_admin',
            'admin',
            'moderator',
            'editor',
            'viewer',
        ];

        foreach ($roles as $role) {
            Role::findOrCreate($role, 'web');
        }
    }
}
