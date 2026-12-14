<?php

use AIArmada\Authz\Features\Authorization\Models\Role;
use App\Features\Institutions\Models\Institution;
use App\Models\User;
use App\Platform\Mcp\McpTokenManager;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

it('issues a bearer token for an admin-capable user', function () {
    $user = tokenCommandUser('super_admin');

    $this->artisan('mcp:token', [
        'email' => $user->email,
        'name' => 'copilot-mcp',
    ])->expectsOutputToContain('Bearer ')
        ->assertSuccessful();

    expect($user->fresh()->tokens()->value('abilities'))->toBe([McpTokenManager::ADMIN_ABILITY]);
});

it('issues a bearer token for a member-capable user when the member server is requested', function () {
    $user = User::factory()->create([
        'phone' => '+60112223344',
        'phone_verified_at' => now(),
    ]);
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    addTestMember($institution, $user, 'admin');

    $this->artisan('mcp:token', [
        'email' => $user->email,
        'name' => 'copilot-member-mcp',
        '--server' => 'member',
    ])->expectsOutputToContain('Bearer ')
        ->assertSuccessful();

    expect($user->fresh()->tokens()->value('abilities'))->toBe([McpTokenManager::MEMBER_ABILITY]);
});

it('rejects users without application admin access', function () {
    $user = User::factory()->create();

    $this->artisan('mcp:token', [
        'email' => $user->email,
        'name' => 'copilot-mcp',
    ])->expectsOutputToContain('does not have application admin access')
        ->assertFailed();
});

it('rejects member token issuance for users without member MCP access', function () {
    $user = User::factory()->create();

    $this->artisan('mcp:token', [
        'email' => $user->email,
        'name' => 'copilot-member-mcp',
        '--server' => 'member',
    ])->expectsOutputToContain('does not have member MCP access')
        ->assertFailed();
});

function tokenCommandUser(string $role): User
{
    if (! Role::query()->where('name', $role)->where('guard_name', 'web')->exists()) {
        $roleRecord = new Role;
        $roleRecord->forceFill([
            'id' => (string) Str::uuid(),
            'name' => $role,
            'guard_name' => 'web',
        ])->save();
    }

    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

it('rejects token issuance from a deleted account instance', function () {
    $user = tokenCommandUser('super_admin');
    $stale = User::query()->findOrFail($user->getKey());
    $user->delete();

    expect(fn () => app(McpTokenManager::class)->issue($stale, McpTokenManager::ADMIN_SERVER, 'stale-token'))
        ->toThrow(ModelNotFoundException::class)
        ->and($stale->tokens()->exists())->toBeFalse();
});
