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

it('fails when a directory rank expression index is missing', function (): void {
    config()->set('addressing.features.spatial.postgis', true);

    DB::shouldReceive('scalar')->once()->with('show server_version_num')->andReturn(190000);
    DB::shouldReceive('scalar')->once()->with("select count(*) from pg_extension where extname in ('pg_trgm', 'postgis')")->andReturn(2);
    DB::shouldReceive('scalar')->once()->with(Mockery::on(static fn (string $sql): bool => str_contains($sql, 'i.indisvalid') && str_contains($sql, 'pg_get_indexdef') && str_contains($sql, 'current_schema()')))->andReturn(1);

    $this->artisan('discovery:verify-database')
        ->expectsOutput('Both md5 directory rank expression indexes must be valid and match the directory query (institutions_md5_rank_idx, persons_md5_rank_idx).')
        ->assertFailed();
});

it('accepts the canonical PostgreSQL rank indexes and spatial prerequisites', function (): void {
    config()->set('addressing.features.spatial.postgis', true);

    $this->artisan('discovery:verify-database')->assertSuccessful();
});

it('rejects a directory rank index with the expected name but an incompatible definition', function (string $definition): void {
    config()->set('addressing.features.spatial.postgis', true);

    DB::statement('DROP INDEX institutions_md5_rank_idx');
    DB::statement($definition);

    $this->artisan('discovery:verify-database')
        ->expectsOutput('Both md5 directory rank expression indexes must be valid and match the directory query (institutions_md5_rank_idx, persons_md5_rank_idx).')
        ->assertFailed();
})->with([
    'wrong expression' => 'CREATE INDEX institutions_md5_rank_idx ON institutions (id, name)',
    'wrong collation' => 'CREATE INDEX institutions_md5_rank_idx ON institutions ((md5(id::text) COLLATE "POSIX"), id)',
    'wrong direction' => 'CREATE INDEX institutions_md5_rank_idx ON institutions ((md5(id::text) COLLATE "C") DESC, id)',
    'partial index' => 'CREATE INDEX institutions_md5_rank_idx ON institutions ((md5(id::text) COLLATE "C"), id) WHERE name IS NOT NULL',
]);
