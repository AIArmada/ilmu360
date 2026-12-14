<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

it('fails the spatial verification gate before connecting when postgis is disabled', function (): void {
    config()->set('addressing.features.spatial.postgis', false);

    DB::shouldReceive('scalar')->never();

    $this->artisan('discovery:verify-database')
        ->expectsOutput('The addressing PostGIS configuration must be enabled.')
        ->assertFailed();
});

it('fails the spatial verification gate for missing postgis extension', function (): void {
    config()->set('addressing.features.spatial.postgis', true);

    DB::shouldReceive('scalar')->once()->with('show server_version_num')->andReturn(190000);
    DB::shouldReceive('scalar')->once()->with("select count(*) from pg_extension where extname in ('pg_trgm', 'postgis')")->andReturn(1);

    $this->artisan('discovery:verify-database')
        ->expectsOutput('Both pg_trgm and postgis must be installed.')
        ->assertFailed();
});
