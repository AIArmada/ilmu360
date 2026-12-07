<?php

declare(strict_types=1);

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;

it('seeds the canonical ilmu360.com admin user accounts', function (): void {
    $this->seed([
        PermissionSeeder::class,
        RoleSeeder::class,
        UserSeeder::class,
    ]);

    expect(User::query()->pluck('email')->all())
        ->toContain(
            'superadmin@ilmu360.com',
            'admin@ilmu360.com',
            'moderator@ilmu360.com',
            'editor@ilmu360.com',
            'viewer@ilmu360.com',
            'user@ilmu360.com',
        )
        ->not->toContain(
            'superadmin@ilmu360.my',
            'admin@ilmu360.my',
            'moderator@ilmu360.my',
            'editor@ilmu360.my',
            'viewer@ilmu360.my',
            'user@ilmu360.my',
        );
});

it('does not seed or overwrite privileged demo accounts outside local, testing and staging', function (string $environment): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
    $user = User::query()->whereHas('roles', fn ($query) => $query->where('name', 'super_admin'))->firstOrFail();
    $user->forceFill(['password' => Illuminate\Support\Facades\Hash::make('changed-example-password')])->saveOrFail();
    $password = $user->getRawOriginal('password');
    $count = User::query()->count();
    $originalEnvironment = app()->environment();
    app()['env'] = $environment;

    try {
        (new UserSeeder)->run();

        expect(User::query()->count())->toBe($count)
            ->and($user->fresh()->getRawOriginal('password'))->toBe($password)
            ->and($user->fresh()->hasRole('super_admin'))->toBeTrue();
    } finally {
        app()['env'] = $originalEnvironment;
    }
})->with(['production', 'preview']);

it('does not create demo accounts in an empty production or preview database', function (string $environment): void {
    $count = User::query()->count();
    $originalEnvironment = app()->environment();
    app()['env'] = $environment;

    try {
        (new UserSeeder)->run();

        expect(User::query()->count())->toBe($count);
    } finally {
        app()['env'] = $originalEnvironment;
    }
})->with(['production', 'preview']);

it('allows explicitly configured staging to seed the demo accounts', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    $originalEnvironment = app()->environment();
    app()['env'] = 'staging';

    try {
        (new UserSeeder)->run();

        expect(User::query()->where('email', 'superadmin@ilmu360.com')->firstOrFail()->hasRole('super_admin'))->toBeTrue();
    } finally {
        app()['env'] = $originalEnvironment;
    }
});
