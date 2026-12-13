<?php

use AIArmada\Addressing\Database\Seeders\AddressingSeeder;
use AIArmada\Events\Features\Venues\Models\VenueSpaceType;
use App\Features\Places\Models\Space;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DonationBankCatalogSeeder;
use Database\Seeders\FacilityTypeSeeder;
use Database\Seeders\InspirationSeeder;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ProductionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ScopedMemberRolesSeeder;
use Database\Seeders\SpaceSeeder;
use Database\Seeders\VenueSpaceTypeSeeder;
use Illuminate\Support\Arr;

it('delegates default seeding to the production-safe seeder outside local, testing and staging', function (string $environment) {
    $originalEnvironment = app()->environment();
    app()['env'] = $environment;

    try {
        $seeder = new class extends DatabaseSeeder
        {
            /**
             * @var array<int, class-string>
             */
            public array $calledSeeders = [];

            /**
             * @param  array<class-string>|class-string  $class
             */
            public function call($class, $silent = false, array $parameters = []): static
            {
                $this->calledSeeders = array_merge($this->calledSeeders, Arr::wrap($class));

                return $this;
            }
        };

        $seeder->run();

        expect($seeder->calledSeeders)->toBe([ProductionSeeder::class]);
    } finally {
        app()['env'] = $originalEnvironment;
    }
})->with(['production', 'preview']);

it('production seeder only calls deterministic bootstrap seeders', function () {
    $seeder = new class extends ProductionSeeder
    {
        /**
         * @var array<int, class-string>
         */
        public array $calledSeeders = [];

        /**
         * @param  array<class-string>|class-string  $class
         */
        public function call($class, $silent = false, array $parameters = []): static
        {
            $this->calledSeeders = array_merge($this->calledSeeders, Arr::wrap($class));

            return $this;
        }
    };

    $seeder->run();

    expect($seeder->calledSeeders)->toBe([
        AddressingSeeder::class,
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
});

it('seeds common spaces deterministically without factories', function () {
    (new SpaceSeeder)->run();

    expect(Space::query()->count())->toBe(20)
        ->and(Space::query()->where('name', 'Dewan Utama')->first())
        ->not->toBeNull()
        ->and(Space::query()->where('name', 'Dewan Utama')->value('slug'))
        ->toBe('dewan-utama')
        ->and(Space::query()->where('name', 'Dewan Utama')->value('status'))
        ->toBe('active');
});

it('preserves curated shared spaces and disabled space types during production seeding', function (): void {
    $this->seed(SpaceSeeder::class);
    $space = Space::query()->whereNull('venue_id')->where('name', 'Dewan Utama')->sole();
    $type = VenueSpaceType::query()->where('code', 'hall')->sole();
    $space->forceFill(['status' => 'inactive', 'visibility' => 'private', 'capacity' => 250])->save();
    $type->forceFill(['is_active' => false])->save();

    $this->seed(SpaceSeeder::class);

    expect($space->refresh()->status)->toBe('inactive')
        ->and($space->visibility)->toBe('private')
        ->and($space->capacity)->toBe(250)
        ->and($type->refresh()->is_active)->toBeFalse();
});
