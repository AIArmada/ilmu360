<?php

declare(strict_types=1);

use App\Features\Community\Actions\PublishCommunityReleaseAction;
use App\Features\Community\Models\CommunityRelease;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Spatie\Permission\PermissionRegistrar;

it('requires seven complete days after the UTC month boundary before publishing community evidence', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-08T00:00:00Z'));
    setPermissionsTeamId(null);
    $this->seed(RoleSeeder::class);
    $staff = User::factory()->create();
    $staff->assignRole('admin');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect(fn () => PublishCommunityReleaseAction::run(
        '2026-05', 'user', (string) $staff->getKey(), CarbonImmutable::parse('2026-06-07T23:59:59Z'),
    ))->toThrow(InvalidArgumentException::class, 'at least 7 days ago')
        ->and(fn () => PublishCommunityReleaseAction::run(
            '2026-05', 'user', (string) $staff->getKey(), CarbonImmutable::parse('2026-06-08T00:00:00Z'),
        ))->toThrow(InvalidArgumentException::class, 'Insufficient data')
        ->and(CommunityRelease::query()->count())->toBe(0);
});

it('rejects malformed publisher identifiers before querying the account directory', function (): void {
    expect(fn () => PublishCommunityReleaseAction::run(
        '2026-05', 'user', 'invalid-uuid', CarbonImmutable::parse('2026-06-08T00:00:00Z'),
    ))->toThrow(InvalidArgumentException::class, 'staff/admin user identity')
        ->and(CommunityRelease::query()->count())->toBe(0);
});

it('rejects future decision timestamps before reading community evidence', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-07T23:59:59Z'));
    setPermissionsTeamId(null);
    $this->seed(RoleSeeder::class);
    $staff = User::factory()->create();
    $staff->assignRole('admin');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->mock(App\Features\ShareTracking\Api\ShareOutcomeEvidenceReader::class)->shouldNotReceive('forWindow');

    expect(fn () => PublishCommunityReleaseAction::run(
        '2026-05', 'user', (string) $staff->getKey(), CarbonImmutable::parse('2026-06-08T00:00:00Z'),
    ))->toThrow(InvalidArgumentException::class, 'Decision timestamp cannot be in the future.')
        ->and(CommunityRelease::query()->count())->toBe(0);
});
