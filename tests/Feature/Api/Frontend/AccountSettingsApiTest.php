<?php

use AIArmada\Authz\Features\Authorization\Models\Role;
use App\Features\Identity\Api\AccountPreferences;
use App\Features\Identity\Api\PrayerType;
use App\Features\Institutions\Models\Institution;
use App\Models\User;
use App\Platform\Mcp\McpTokenManager;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

it('normalizes missing optional account settings fields as empty strings', function () {
    $user = User::factory()->create([
        'name' => 'Blank Profile User',
        'email' => 'blank-profile@example.test',
        'phone' => null,
        'timezone' => null,
        'email_verified_at' => null,
        'phone_verified_at' => null,
    ]);

    Sanctum::actingAs($user);

    $response = $this->getJson(route('api.client.account-settings.show'));

    $response->assertOk();

    expect($response->json('data.profile'))->toEqual([
        'name' => 'Blank Profile User',
        'email' => 'blank-profile@example.test',
        'phone' => '',
        'timezone' => '',
        'daily_prayer_institution_ids' => [],
        'friday_prayer_institution_ids' => [],
        'email_verified_at' => null,
        'phone_verified_at' => null,
    ]);
});

it('shows the authenticated account settings profile contract', function () {
    $dailyInstitution = Institution::factory()->create([
        'name' => 'Masjid Harian API',
        'status' => 'verified',
    ]);
    $fridayInstitution = Institution::factory()->create([
        'name' => 'Masjid Jumaat API',
        'status' => 'verified',
    ]);

    $user = User::factory()->create([
        'name' => 'API Settings User',
        'email' => 'settings@example.test',
        'phone' => '+60112223344',
        'timezone' => 'Asia/Kuala_Lumpur',
        'email_verified_at' => now()->subHour()->startOfSecond(),
        'phone_verified_at' => now()->subMinutes(20)->startOfSecond(),
    ]);

    app(AccountPreferences::class)->syncPrayerInstitutions((string) $user->getKey(), PrayerType::Daily, [$dailyInstitution->id]);
    app(AccountPreferences::class)->syncPrayerInstitutions((string) $user->getKey(), PrayerType::Friday, [$fridayInstitution->id]);

    Sanctum::actingAs($user);

    $response = $this->getJson(route('api.client.account-settings.show'));

    $response->assertOk()
        ->assertJsonPath('meta.request_id', fn (string $requestId) => filled($requestId));

    expect($response->json('data.profile'))->toEqual([
        'name' => 'API Settings User',
        'email' => 'settings@example.test',
        'phone' => '+60112223344',
        'timezone' => 'Asia/Kuala_Lumpur',
        'daily_prayer_institution_ids' => [$dailyInstitution->id],
        'friday_prayer_institution_ids' => [$fridayInstitution->id],
        'email_verified_at' => $user->fresh()->email_verified_at?->toIso8601String(),
        'phone_verified_at' => $user->fresh()->phone_verified_at?->toIso8601String(),
    ]);
});

it('returns the updated account settings profile payload after saving', function () {
    $dailyInstitution = Institution::factory()->create([
        'name' => 'Masjid Harian Baru',
        'status' => 'verified',
    ]);
    $secondDailyInstitution = Institution::factory()->create([
        'name' => 'Surau Harian Baru',
        'status' => 'verified',
    ]);
    $fridayInstitution = Institution::factory()->create([
        'name' => 'Masjid Jumaat Baru',
        'status' => 'verified',
    ]);

    $user = User::factory()->create([
        'name' => 'Original User',
        'email' => 'original@example.test',
        'phone' => '+60117778899',
        'timezone' => 'UTC',
        'email_verified_at' => now()->subDay()->startOfSecond(),
        'phone_verified_at' => now()->subHours(12)->startOfSecond(),
    ]);

    Sanctum::actingAs($user);

    $response = $this->putJson(route('api.client.account-settings.update'), [
        'name' => 'Updated API User',
        'email' => 'original@example.test',
        'phone' => '+60117778899',
        'timezone' => 'Asia/Kuala_Lumpur',
        'daily_prayer_institution_ids' => [$dailyInstitution->id, $secondDailyInstitution->id],
        'friday_prayer_institution_ids' => [$fridayInstitution->id],
    ]);

    $response->assertOk()
        ->assertJsonPath('message', __('Account settings updated.'))
        ->assertJsonPath('meta.request_id', fn (string $requestId) => filled($requestId));

    $user->refresh();

    expect($response->json('data.profile'))->toEqual([
        'name' => 'Updated API User',
        'email' => 'original@example.test',
        'phone' => '+60117778899',
        'timezone' => 'Asia/Kuala_Lumpur',
        'daily_prayer_institution_ids' => [$dailyInstitution->id, $secondDailyInstitution->id],
        'friday_prayer_institution_ids' => [$fridayInstitution->id],
        'email_verified_at' => $user->email_verified_at?->toIso8601String(),
        'phone_verified_at' => $user->phone_verified_at?->toIso8601String(),
    ])
        ->and($user->name)->toBe('Updated API User')
        ->and($user->timezone)->toBe('Asia/Kuala_Lumpur')
        ->and(app(AccountPreferences::class)->read((string) $user->getKey())->dailyPrayerInstitutionIds)->toContain($dailyInstitution->id)
        ->toContain($secondDailyInstitution->id)
        ->toHaveCount(2)
        ->and(app(AccountPreferences::class)->read((string) $user->getKey())->fridayPrayerInstitutionIds)->toBe([$fridayInstitution->id]);
});

it('preserves omitted account settings fields during sparse updates', function () {
    $dailyInstitution = Institution::factory()->create([
        'name' => 'Masjid Harian Asal',
        'status' => 'verified',
    ]);
    $fridayInstitution = Institution::factory()->create([
        'name' => 'Masjid Jumaat Asal',
        'status' => 'verified',
    ]);

    $user = User::factory()->create([
        'name' => 'Sparse User',
        'email' => 'sparse@example.test',
        'phone' => '+60123334444',
        'timezone' => 'Asia/Kuala_Lumpur',
        'email_verified_at' => now()->subDay()->startOfSecond(),
        'phone_verified_at' => now()->subHours(12)->startOfSecond(),
    ]);

    app(AccountPreferences::class)->syncPrayerInstitutions((string) $user->getKey(), PrayerType::Daily, [$dailyInstitution->id]);
    app(AccountPreferences::class)->syncPrayerInstitutions((string) $user->getKey(), PrayerType::Friday, [$fridayInstitution->id]);

    Sanctum::actingAs($user);

    $response = $this->putJson(route('api.client.account-settings.update'), [
        'name' => 'Sparse User Updated',
    ]);

    $response->assertOk()
        ->assertJsonPath('message', __('Account settings updated.'))
        ->assertJsonPath('meta.request_id', fn (string $requestId) => filled($requestId));

    $user->refresh();

    expect($user->name)->toBe('Sparse User Updated')
        ->and($user->email)->toBe('sparse@example.test')
        ->and($user->phone)->toBe('+60123334444')
        ->and($user->timezone)->toBe('Asia/Kuala_Lumpur')
        ->and(app(AccountPreferences::class)->read((string) $user->getKey())->dailyPrayerInstitutionIds)->toBe([$dailyInstitution->id])
        ->and(app(AccountPreferences::class)->read((string) $user->getKey())->fridayPrayerInstitutionIds)->toBe([$fridayInstitution->id])
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->phone_verified_at)->not->toBeNull();
});

it('clears prayer institution preferences with empty arrays', function () {
    $dailyInstitution = Institution::factory()->create(['status' => 'verified']);
    $fridayInstitution = Institution::factory()->create(['status' => 'verified']);

    $user = User::factory()->create([
        'name' => 'Clearing User',
        'email' => 'clearing@example.test',
        'phone' => '+60124445555',
    ]);

    app(AccountPreferences::class)->syncPrayerInstitutions((string) $user->getKey(), PrayerType::Daily, [$dailyInstitution->id]);
    app(AccountPreferences::class)->syncPrayerInstitutions((string) $user->getKey(), PrayerType::Friday, [$fridayInstitution->id]);

    Sanctum::actingAs($user);

    $response = $this->putJson(route('api.client.account-settings.update'), [
        'name' => 'Clearing User',
        'daily_prayer_institution_ids' => [],
        'friday_prayer_institution_ids' => [],
    ]);

    $response->assertOk();

    $user->refresh();

    expect($response->json('data.profile.daily_prayer_institution_ids'))->toBe([])
        ->and($response->json('data.profile.friday_prayer_institution_ids'))->toBe([])
        ->and(app(AccountPreferences::class)->read((string) $user->getKey())->dailyPrayerInstitutionIds)->toBeEmpty()
        ->and(app(AccountPreferences::class)->read((string) $user->getKey())->fridayPrayerInstitutionIds)->toBeEmpty();
});

it('rejects inactive or unknown prayer institution ids', function () {
    $inactiveInstitution = Institution::factory()->create(['status' => 'inactive']);

    $user = User::factory()->create([
        'email' => 'invalid-prayer@example.test',
        'phone' => '+60125556666',
    ]);

    Sanctum::actingAs($user);

    $this->putJson(route('api.client.account-settings.update'), [
        'name' => $user->name,
        'daily_prayer_institution_ids' => [$inactiveInstitution->id],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['daily_prayer_institution_ids']);

    $this->putJson(route('api.client.account-settings.update'), [
        'name' => $user->name,
        'friday_prayer_institution_ids' => [(string) Str::uuid()],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['friday_prayer_institution_ids']);
});

it('lists, creates, and revokes member MCP tokens through account settings', function () {
    $institution = Institution::factory()->create([
        'name' => 'MCP Token Institution',
        'status' => 'verified',
    ]);

    $user = User::factory()->create([
        'name' => 'MCP Token User',
        'phone' => '+60112223344',
        'phone_verified_at' => now(),
    ]);

    addTestMember($institution, $user, 'admin');

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.forms.account-settings'))
        ->assertOk()
        ->assertJsonPath('data.mcp_tokens_endpoint', route('api.client.account-settings.mcp-tokens.index'))
        ->assertJsonPath('data.mcp_token_store_endpoint', route('api.client.account-settings.mcp-tokens.store'))
        ->assertJsonPath('data.mcp_servers.member.endpoint', url('/mcp/member'));

    $this->getJson(route('api.client.account-settings.mcp-tokens.index'))
        ->assertOk()
        ->assertJsonPath('data.tokens', []);

    $createResponse = $this->postJson(route('api.client.account-settings.mcp-tokens.store'), [
        'name' => 'VS Code Member MCP',
        'server' => 'member',
    ])->assertCreated();

    $tokenId = $createResponse->json('data.token_meta.id');

    expect($createResponse->json('data.token'))->toBeString()
        ->and($createResponse->json('data.token_meta.server'))->toBe('member')
        ->and($user->fresh()->tokens()->value('abilities'))->toBe([McpTokenManager::MEMBER_ABILITY]);

    $this->getJson(route('api.client.account-settings.mcp-tokens.index'))
        ->assertOk()
        ->assertJsonPath('data.tokens.0.name', 'VS Code Member MCP')
        ->assertJsonPath('data.tokens.0.server', 'member')
        ->assertJsonPath('data.tokens.0.endpoint', url('/mcp/member'));

    $this->deleteJson(route('api.client.account-settings.mcp-tokens.destroy', ['tokenId' => $tokenId]))
        ->assertOk()
        ->assertJsonPath('message', 'MCP token revoked successfully.');

    expect($user->fresh()->tokens()->count())->toBe(0);
});

it('forbids MCP token management for authenticated users without MCP access', function () {
    $user = User::factory()->create();

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.account-settings.mcp-tokens.index'))
        ->assertForbidden();

    $this->postJson(route('api.client.account-settings.mcp-tokens.store'), [
        'name' => 'No Access MCP',
        'server' => 'member',
    ])->assertForbidden();
});

it('does not expose unscoped MCP tokens as server tokens', function () {
    if (! Role::query()->where('name', 'super_admin')->where('guard_name', 'web')->exists()) {
        $role = new Role;
        $role->forceFill([
            'id' => (string) Str::uuid(),
            'name' => 'super_admin',
            'guard_name' => 'web',
        ])->save();
    }

    $user = User::factory()->create();
    $user->assignRole('super_admin');
    $nonMcpToken = $user->createToken('admin-mcp-token');

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.account-settings.mcp-tokens.index'))
        ->assertOk()
        ->assertJsonPath('data.tokens', []);

    $this->deleteJson(route('api.client.account-settings.mcp-tokens.destroy', [
        'tokenId' => $nonMcpToken->accessToken->getKey(),
    ]))->assertNotFound();

    expect($user->fresh()->tokens()->count())->toBe(1);
});

it('rejects persisted MCP credentials on authenticated and optional-auth HTTP API routes', function (string $ability): void {
    $user = User::factory()->create();
    $token = $user->createToken('MCP only', [$ability])->plainTextToken;

    $this->withToken($token)->getJson('/api/v1/user')->assertForbidden();
    $this->withToken($token)->putJson('/api/v1/account-settings', ['name' => 'Forbidden update'])->assertForbidden();
    $this->withToken($token)->postJson('/api/v1/account-settings/mcp-tokens', [])->assertForbidden();
    $this->withToken($token)->getJson('/api/v1/events')->assertForbidden();
    $this->withToken($token)->deleteJson('/api/v1/user')->assertForbidden();

    expect($user->fresh()->name)->not->toBe('Forbidden update')
        ->and($user->fresh()->tokens()->count())->toBe(1);
})->with([McpTokenManager::ADMIN_ABILITY, McpTokenManager::MEMBER_ABILITY]);

it('preserves ordinary bearer token access to the HTTP API', function (): void {
    $user = User::factory()->create();
    $token = $user->createToken('Ordinary API')->plainTextToken;

    $this->withToken($token)->getJson('/api/v1/user')->assertOk();
});

it('rejects vetoed profile and administrative account saves', function (string $operation): void {
    $user = User::factory()->create();
    $original = $user->fresh()->getAttributes();
    $count = User::query()->count();
    $store = app(App\Features\Identity\Api\AccountSettingsStore::class);

    User::saving(static fn (): bool => false);

    expect(fn () => match ($operation) {
        'profile' => $store->updateProfile((string) $user->getKey(), new App\Features\Identity\Api\AccountProfileUpdate(
            name: 'Vetoed account',
            email: $user->email,
            phone: $user->phone,
            timezone: $user->timezone,
        )),
        'update' => $store->updateAdministrative((string) $user->getKey(), ['name' => 'Vetoed account']),
        'create' => $store->createAdministrative(['name' => 'Vetoed account', 'email' => 'vetoed@example.test', 'password' => 'not-a-real-password']),
    })->toThrow(RuntimeException::class, 'vetoed')
        ->and($user->fresh()->getAttributes())->toBe($original)
        ->and(User::query()->count())->toBe($count);
})->with(['profile', 'update', 'create']);

it('rejects a vetoed account deletion', function (): void {
    $user = User::factory()->create();

    User::deleting(static fn (): bool => false);

    expect(fn () => app(App\Features\Identity\Api\AccountSettingsStore::class)->delete((string) $user->getKey()))
        ->toThrow(RuntimeException::class, 'vetoed');

    $this->assertModelExists($user);
});

it('rejects a vetoed password reset before emitting the reset event', function (string $operation): void {
    $user = User::factory()->create();
    $original = $user->fresh()->getAttributes();
    $access = app(App\Features\Identity\Api\AccountAccess::class);
    Illuminate\Support\Facades\Event::fake([Illuminate\Auth\Events\PasswordReset::class]);

    User::saving(static fn (): bool => false);

    expect(fn () => $operation === 'api'
        ? $access->resetPassword((string) $user->getKey(), 'a-new-password')
        : $access->persistResetPassword((string) $user->getKey(), 'a-new-password'))
        ->toThrow(RuntimeException::class, 'vetoed')
        ->and($user->fresh()->getAttributes())->toBe($original);

    Illuminate\Support\Facades\Event::assertNotDispatched(Illuminate\Auth\Events\PasswordReset::class);
})->with(['api', 'web']);

it('does not return a social account snapshot for vetoed linking', function (): void {
    $user = User::factory()->create();
    App\Features\Identity\Models\SocialAccount::saving(static fn (): bool => false);

    expect(fn () => app(App\Features\Identity\Actions\LinkSocialAccountAction::class)->handle(
        (string) $user->getKey(), 'google', 'vetoed-provider', null,
    ))->toThrow(RuntimeException::class, 'vetoed');

    $this->assertDatabaseMissing('socialite', ['user_id' => $user->getKey(), 'provider_id' => 'vetoed-provider']);
});

it('rejects oversized and malformed account settings before modifying the profile', function (string $field, mixed $value): void {
    $user = User::factory()->create();
    $original = $user->fresh()->getAttributes();
    Sanctum::actingAs($user);

    $this->putJson(route('api.client.account-settings.update'), [
        'name' => 'Must not persist',
        $field => $value,
    ])->assertUnprocessable()->assertJsonValidationErrors($field);

    expect($user->fresh()->getAttributes())->toBe($original);
})->with([
    'phone length' => ['phone', str_repeat('1', 21)],
    'daily count' => ['daily_prayer_institution_ids', array_fill(0, 101, 'invalid')],
    'friday count' => ['friday_prayer_institution_ids', array_fill(0, 101, 'invalid')],
    'daily shape' => ['daily_prayer_institution_ids', ['first' => 'invalid']],
    'friday shape' => ['friday_prayer_institution_ids', ['first' => 'invalid']],
]);

it('rejects persisted MCP credentials on the optional-auth web share endpoint', function (string $ability): void {
    $user = User::factory()->create();
    $token = $user->createToken('MCP only', [$ability])->plainTextToken;

    $this->withToken($token)->getJson('/kongsi/payload')->assertForbidden();
})->with(['mcp:admin', 'mcp:member']);

it('does not issue usable-looking tokens when token persistence is vetoed', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    addTestMember($institution, $user, 'admin');

    \Laravel\Sanctum\PersonalAccessToken::creating(static fn (): bool => false);

    expect(fn () => app(\App\Features\Identity\Api\AccountSettingsStore::class)->createToken((string) $user->getKey(), 'Vetoed API'))
        ->toThrow(RuntimeException::class, 'Account token creation was vetoed.')
        ->and(fn () => app(McpTokenManager::class)->issue($user, McpTokenManager::MEMBER_SERVER, 'Vetoed MCP'))
        ->toThrow(RuntimeException::class, 'MCP token creation was vetoed.')
        ->and($user->tokens()->count())->toBe(0);
});
