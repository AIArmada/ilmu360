<?php

use App\Features\GitHubIssues\EntryPoints\Mcp\Tools\AdminCreateGitHubIssueTool;
use App\Models\User;
use App\Platform\Mcp\Servers\AdminServer;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;

require_once dirname(__DIR__, 2). '/Support/AdminServerFixtures.php';

it('denies blocked feedback reporters through the admin MCP issue tool', function (): void {
    configureGithubIssueReportingForMcp();
    $this->seed(PermissionSeeder::class);
    $actor = adminMcpUser('super_admin');
    $actor->givePermissionTo('feedback.blocked');
    Http::fake();

    expect($actor->canSubmitIntegrationFeedback())->toBeFalse();

    AdminServer::actingAs($actor)
        ->tool(AdminCreateGitHubIssueTool::class, [
            'category' => 'bug',
            'title' => 'Blocked issue report',
            'summary' => 'Blocked feedback reporters must not contact GitHub.',
            'platform' => 'chatgpt',
        ])
        ->assertHasErrors([$actor->integrationFeedbackBanMessage()]);

    Http::assertNothingSent();
});

it('rejects a Passport token without MCP scope before admin server dispatch', function (): void {
    $admin = adminMcpUser('super_admin');
    Passport::actingAs(adminPassportUser($admin), []);

    $this->postJson('/mcp/admin', [])->assertForbidden();
});

it('shares the GitHub issue write budget across MCP and HTTP', function (): void {
    configureGithubIssueReportingForMcp();
    config()->set('services.github.issues.admin_copilot_assignment_enabled', false);
    $actor = adminMcpUser('super_admin');
    Http::fake([
        'https://api.github.com/repos/AIArmada/ilmu360/issues' => Http::response([
            'number' => 123,
            'title' => 'Issue report',
            'url' => 'https://api.github.com/repos/AIArmada/ilmu360/issues/123',
            'html_url' => 'https://github.com/AIArmada/ilmu360/issues/123',
        ], 201),
    ]);

    $payload = [
        'category' => 'bug',
        'title' => 'Issue report',
        'summary' => 'Verify the common write budget across issue report entry points.',
        'platform' => 'chatgpt',
    ];

    for ($index = 0; $index < 2; $index++) {
        AdminServer::actingAs($actor)->tool(AdminCreateGitHubIssueTool::class, $payload)->assertOk();
    }

    Laravel\Sanctum\Sanctum::actingAs($actor);
    $this->postJson(route('api.client.github-issues.store'), $payload)->assertCreated();
    $this->postJson(route('api.client.github-issues.store'), $payload)
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'github_issue_rate_limited')
        ->assertHeader('Retry-After');

    AdminServer::actingAs($actor)->tool(AdminCreateGitHubIssueTool::class, $payload)
        ->assertHasErrors(['Issue submission limit reached. Try again later.']);

    Http::assertSentCount(3);

    Laravel\Sanctum\Sanctum::actingAs(User::factory()->create());
    $this->postJson(route('api.client.github-issues.store'), $payload)->assertCreated();
    Http::assertSentCount(4);
});
