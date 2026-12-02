<?php

use AIArmada\Authz\Features\Authorization\Models\Role;
use App\Models\User;
use App\Platform\Diagnostics\EntryPoints\Mcp\Tools\AdminReadDebugLogTool;
use App\Platform\Mcp\Servers\AdminServer;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Return the process-specific log path so parallel workers don't share a log file.
 */
function debugLogTestPath(): string
{
    $token = $_SERVER['TEST_TOKEN'] ?? null;
    $suffix = $token ? "-test-{$token}" : '-test';

    return storage_path("logs/laravel{$suffix}.log");
}

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    // Configure Laravel's single channel to write to a worker-specific log file
    // so parallel processes don't contaminate each other's log assertions.
    $logPath = debugLogTestPath();
    config()->set('logging.channels.single.path', $logPath);

    @unlink($logPath);
});

afterEach(function (): void {
    @unlink(debugLogTestPath());
});

it('returns mcp.image_upload log lines for admins', function (): void {
    $admin = debugLogAdminUser();

    $logPath = debugLogTestPath();

    file_put_contents($logPath, implode(PHP_EOL, [
        '[2026-05-02 12:00:00] local.DEBUG: mcp.image_upload: start {"event":"test-event"}',
        '[2026-05-02 12:00:01] local.DEBUG: Some other log entry',
        '[2026-05-02 12:00:02] local.DEBUG: mcp.image_upload: complete {"media_id":"abc-123"}',
    ]).PHP_EOL);

    AdminServer::actingAs($admin)
        ->tool(AdminReadDebugLogTool::class, ['filter' => 'mcp.image_upload'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('filter', 'mcp.image_upload')
            ->where('all', false)
            ->where('total_matched', 2)
            ->where('lines.0', '[2026-05-02 12:00:00] local.DEBUG: mcp.image_upload: start')
            ->where('lines.1', '[2026-05-02 12:00:02] local.DEBUG: mcp.image_upload: complete')
            ->etc());
});

it('respects the lines limit', function (): void {
    $admin = debugLogAdminUser();

    $logPath = debugLogTestPath();
    $allLines = array_map(
        fn (int $i): string => "[2026-05-02 12:00:0{$i}] local.DEBUG: mcp.image_upload: start {\"duration_ms\":{$i}}",
        range(0, 9),
    );
    file_put_contents($logPath, implode(PHP_EOL, $allLines).PHP_EOL);

    AdminServer::actingAs($admin)
        ->tool(AdminReadDebugLogTool::class, ['filter' => 'mcp.image_upload', 'lines' => 3])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('filter', 'mcp.image_upload')
            ->where('all', false)
            ->where('total_matched', 10)
            ->count('lines', 3)
            ->etc());
});

it('returns all matching lines when all is true', function (): void {
    $admin = debugLogAdminUser();

    $logPath = debugLogTestPath();
    $allLines = array_map(
        fn (int $i): string => "[2026-05-02 12:00:0{$i}] local.DEBUG: mcp.image_upload: start {\"duration_ms\":{$i}}",
        range(0, 9),
    );
    file_put_contents($logPath, implode(PHP_EOL, $allLines).PHP_EOL);

    AdminServer::actingAs($admin)
        ->tool(AdminReadDebugLogTool::class, ['filter' => 'mcp.image_upload', 'all' => true])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('filter', 'mcp.image_upload')
            ->where('all', true)
            ->where('total_matched', 10)
            ->count('lines', 10)
            ->etc());
});

it('returns an empty result when no log file exists', function (): void {
    $admin = debugLogAdminUser();

    @unlink(debugLogTestPath());

    AdminServer::actingAs($admin)
        ->tool(AdminReadDebugLogTool::class, ['filter' => 'mcp.image_upload'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('lines', [])
            ->where('total_matched', 0)
            ->where('filter', 'mcp.image_upload')
            ->where('all', false)
            ->etc());
});

it('does not return arbitrary application logs', function (): void {
    $admin = debugLogAdminUser();

    $logPath = debugLogTestPath();
    file_put_contents($logPath, implode(PHP_EOL, [
        '[2026-05-02 12:00:00] local.DEBUG: mcp.image_upload: start',
        '[2026-05-02 12:00:01] local.DEBUG: custom.channel: my entry',
    ]).PHP_EOL);

    AdminServer::actingAs($admin)
        ->tool(AdminReadDebugLogTool::class, ['filter' => 'custom.channel'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('filter', 'custom.channel')
            ->where('all', false)
            ->where('total_matched', 0)
            ->where('lines', [])
            ->etc());
});

it('reads mcp tool execution logs by default for admins', function (): void {
    $admin = debugLogAdminUser();

    AdminServer::actingAs($admin)
        ->tool(AdminReadDebugLogTool::class, ['filter' => 'custom.channel'])
        ->assertOk();

    AdminServer::actingAs($admin)
        ->tool(AdminReadDebugLogTool::class, ['all' => true])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('filter', 'mcp.tool_execution')
            ->where('all', true)
            ->where('total_matched', fn (int $value): bool => $value >= 2)
            ->where('lines.0', fn (string $line): bool => str_contains($line, 'mcp.tool_execution'))
            ->etc());
});

it('admin debug log tool is registered and marked read-only', function (): void {
    $adminTool = app(AdminReadDebugLogTool::class)->toArray();

    expect($adminTool['annotations'] ?? [])->toMatchArray(['readOnlyHint' => true]);
});

function debugLogAdminUser(): User
{
    $role = 'super_admin';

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

it('caps all matching log lines and keeps the most recent matches', function (): void {
    $admin = debugLogAdminUser();
    file_put_contents(debugLogTestPath(), implode(PHP_EOL, array_map(
        static fn (int $index): string => "[2026-05-02 12:00:00] local.DEBUG: mcp.tool_execution.complete {\"duration_ms\":{$index}}",
        range(1, 1010),
    )).PHP_EOL);

    AdminServer::actingAs($admin)
        ->tool(AdminReadDebugLogTool::class, ['filter' => 'mcp.tool_execution.complete', 'all' => true])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('total_matched', 1010)
            ->where('all', false)
            ->where('scan_truncated', false)
            ->where('truncated', true)
            ->where('lines.0', '[2026-05-02 12:00:00] local.DEBUG: mcp.tool_execution.complete {"duration_ms":11}')
            ->where('lines.999', '[2026-05-02 12:00:00] local.DEBUG: mcp.tool_execution.complete {"duration_ms":1010}')
            ->count('lines', 1000)
            ->etc());
});

it('limits scanning to the recent log window and skips a partial first line', function (): void {
    $admin = debugLogAdminUser();
    file_put_contents(debugLogTestPath(), str_repeat('x', 8 * 1024 * 1024).PHP_EOL.'[2026-05-02 12:00:00] local.DEBUG: mcp.tool_execution.complete'.PHP_EOL);

    AdminServer::actingAs($admin)
        ->tool(AdminReadDebugLogTool::class, ['filter' => 'mcp.tool_execution.complete', 'all' => true])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('total_matched', 1)
            ->where('all', false)
            ->where('scan_truncated', true)
            ->where('truncated', true)
            ->where('lines', ['[2026-05-02 12:00:00] local.DEBUG: mcp.tool_execution.complete'])
            ->etc());
});

it('only exposes allowlisted trace fields and never filters against secret payloads', function (): void {
    $admin = debugLogAdminUser();
    file_put_contents(debugLogTestPath(), implode(PHP_EOL, [
        '[2026-05-02 12:00:00] local.DEBUG: mcp.tool_execution.failed {"message":"private-secret alice@example.com","request_id":"private-secret","duration_ms":42,"server":"admin"}',
        '[2026-05-02 12:00:01] local.ERROR: private-secret',
        '[2026-05-02 12:00:02] local.DEBUG: mcp.tool_execution.complete {"duration_ms":9}',
    ]));

    AdminServer::actingAs($admin)
        ->tool(AdminReadDebugLogTool::class, ['filter' => 'private-secret'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('total_matched', 0)
            ->where('lines', [])
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminReadDebugLogTool::class, ['filter' => 'mcp.tool_execution.failed'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('lines', ['[2026-05-02 12:00:00] local.DEBUG: mcp.tool_execution.failed {"duration_ms":42,"server":"admin"}'])
            ->etc());
});
