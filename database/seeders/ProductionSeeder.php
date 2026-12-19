<?php

declare(strict_types=1);

namespace Database\Seeders;

use AIArmada\Addressing\Database\Seeders\AddressingSeeder;
use Illuminate\Database\Seeder;

class ProductionSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([AddressingSeeder::class]);
        $this->call([
            PermissionSeeder::class,
            RoleSeeder::class,
            ScopedMemberRolesSeeder::class,
            LanguageSeeder::class,
            FacilityTypeSeeder::class,
            VenueSpaceTypeSeeder::class,
            SpaceSeeder::class,
            InspirationSeeder::class,
            DonationBankCatalogSeeder::class,
        ]);
    }
}
