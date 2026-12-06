<?php

use App\Features\Events\EntryPoints\Mcp\Tools\AdminSearchEventsTool;
use App\Features\Events\Models\Event;
use App\Features\GitHubIssues\Api\GitHubIssueReportContract;
use App\Features\GitHubIssues\EntryPoints\Mcp\Tools\AdminCreateGitHubIssueTool;
use App\Features\Institutions\Models\Institution;
use App\Features\Mcp\EntryPoints\Mcp\Prompts\DocumentationToolRoutingPrompt;
use App\Features\Mcp\EntryPoints\Mcp\Resources\McpGuideResource;
use App\Features\Mcp\EntryPoints\Mcp\Tools\AdminDocumentationFetchTool;
use App\Features\Mcp\EntryPoints\Mcp\Tools\AdminDocumentationSearchTool;
use App\Features\Mcp\Services\McpDocumentationPreflight;
use App\Models\User;
use App\Platform\Mcp\McpTokenManager;
use App\Platform\Mcp\Servers\AdminServer;
use App\Platform\Mcp\Tools\Admin\AdminListResourcesTool;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

require_once dirname(__DIR__, 2). '/Support/AdminServerFixtures.php';

it('creates github issues through the admin MCP tool with Copilot model fallback', function () {
    configureGithubIssueReportingForMcp();

    Http::preventStrayRequests();
    Http::fake([
        'https://api.github.com/repos/AIArmada/ilmu360/issues' => Http::sequence()
            ->push(['message' => 'Validation Failed', 'errors' => [['field' => 'agent_assignment.model', 'message' => 'Unsupported model']]], 422)
            ->push([
                'number' => 321,
                'title' => '[Bug] Admin MCP GitHub issue',
                'url' => 'https://api.github.com/repos/AIArmada/ilmu360/issues/321',
                'html_url' => 'https://github.com/AIArmada/ilmu360/issues/321',
            ], 201),
    ]);

    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->tool(AdminCreateGitHubIssueTool::class, [
            'category' => 'bug',
            'title' => 'Admin MCP GitHub issue',
            'summary' => 'The admin MCP GitHub issue tool should fall back to the next configured model when the first one is rejected.',
            'platform' => 'chatgpt',
            'client_name' => 'ChatGPT',
            'client_version' => 'GPT-5.4',
            'tool_name' => 'admin-create-github-issue',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.issue.assigned_to_copilot', true)
            ->where('data.issue.copilot_model', 'GPT-5.2-Codex')
            ->where('data.issue.attempted_models', ['GPT-5.4', 'GPT-5.2-Codex'])
            ->etc());

    Http::assertSentCount(2);
    Http::assertSent(fn ($request): bool => data_get($request->data(), 'agent_assignment.model') === 'GPT-5.4');
    Http::assertSent(fn ($request): bool => data_get($request->data(), 'agent_assignment.model') === 'GPT-5.2-Codex');
    Http::assertSent(fn ($request): bool => data_get($request->data(), 'assignees.0') === 'copilot-swe-agent[bot]');
});

it('creates github issues through the admin MCP tool without Copilot assignment when disabled', function () {
    configureGithubIssueReportingForMcp([
        'admin_copilot_assignment_enabled' => false,
    ]);

    Http::preventStrayRequests();
    Http::fake([
        'https://api.github.com/repos/AIArmada/ilmu360/issues' => Http::response([
            'number' => 322,
            'title' => '[Bug] Admin MCP GitHub issue without Copilot',
            'url' => 'https://api.github.com/repos/AIArmada/ilmu360/issues/322',
            'html_url' => 'https://github.com/AIArmada/ilmu360/issues/322',
        ], 201),
    ]);

    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->tool(AdminCreateGitHubIssueTool::class, [
            'category' => 'bug',
            'title' => 'Admin MCP GitHub issue without Copilot',
            'summary' => 'When Copilot assignment is disabled, the admin MCP issue tool should create a plain issue.',
            'platform' => 'chatgpt',
            'client_name' => 'ChatGPT',
            'client_version' => 'GPT-5.4',
            'tool_name' => 'admin-create-github-issue',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.issue.assigned_to_copilot', false)
            ->where('data.issue.copilot_model', null)
            ->where('data.issue.attempted_models', [])
            ->etc());

    Http::assertSentCount(1);
    Http::assertSent(function ($request): bool {
        $payload = $request->data();

        return $request->method() === 'POST'
            && (string) $request->url() === 'https://api.github.com/repos/AIArmada/ilmu360/issues'
            && data_get($payload, 'assignees') === null
            && data_get($payload, 'agent_assignment') === null;
    });
});

it('hides the admin github issue tool when github issue reporting is disabled', function () {
    configureGithubIssueReportingForMcp(['enabled' => false]);

    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->tool(AdminCreateGitHubIssueTool::class, [
            'category' => 'bug',
            'title' => 'Hidden tool',
            'summary' => 'This should not be callable when disabled.',
            'platform' => 'chatgpt',
        ])
        ->assertHasErrors(['Tool [admin-create-github-issue] not found.']);
});

it('denies non-admin users from admin MCP tools', function () {
    $user = User::factory()->create();

    AdminServer::actingAs($user)
        ->tool(AdminListResourcesTool::class)
        ->assertHasErrors(['Forbidden.']);

    AdminServer::actingAs($user)
        ->tool(AdminSearchEventsTool::class, [
            'time_scope' => 'all',
            'per_page' => 5,
        ])
        ->assertHasErrors(['Forbidden.']);
});

it('registers only the Streamable HTTP methods for admin and member MCP endpoints', function () {
    foreach (['/mcp/admin', '/mcp/member'] as $endpoint) {
        $this->get($endpoint)
            ->assertMethodNotAllowed()
            ->assertHeader('Allow', 'POST');

        $this->head($endpoint)
            ->assertMethodNotAllowed()
            ->assertHeader('Allow', 'POST');

        $this->delete($endpoint)
            ->assertMethodNotAllowed()
            ->assertHeader('Allow', 'POST');
    }
});

it('returns a bearer-auth challenge for unauthenticated admin MCP requests', function () {
    $response = $this->postJson('/mcp/admin', []);

    $response->assertUnauthorized();
    $response->assertHeader('WWW-Authenticate');
    expect((string) $response->headers->get('WWW-Authenticate'))->toContain('Bearer realm="mcp"');
});

it('exposes OAuth metadata for MCP clients', function () {
    $this->getJson('/.well-known/oauth-authorization-server/mcp/admin')
        ->assertOk()
        ->assertJsonPath('authorization_endpoint', route('passport.authorizations.authorize'))
        ->assertJsonPath('token_endpoint', route('passport.token'))
        ->assertJsonPath('registration_endpoint', url('/oauth/mcp/register'))
        ->assertJsonPath('scopes_supported.0', 'mcp:use');

    $this->getJson('/.well-known/oauth-protected-resource/mcp/admin')
        ->assertOk()
        ->assertJsonPath('resource', url('/mcp/admin'))
        ->assertJsonPath('authorization_servers.0', url('/'))
        ->assertJsonPath('scopes_supported.0', 'mcp:use');
});

it('only registers OAuth clients for allowed redirect domains and schemes', function () {
    config()->set('mcp.redirect_domains', [
        'https://ilmu360.test',
        'https://chatgpt.com',
        'http://localhost',
    ]);
    config()->set('mcp.custom_schemes', ['vscode']);

    $this->postJson('/oauth/mcp/register', [
        'client_name' => 'ChatGPT',
        'redirect_uris' => ['https://chatgpt.com/connector/oauth/callback-123'],
    ])->assertOk()
        ->assertJsonPath('redirect_uris.0', 'https://chatgpt.com/connector/oauth/callback-123')
        ->assertJsonPath('scope', 'mcp:use');

    $this->postJson('/oauth/mcp/register', [
        'client_name' => 'Prefix Attack',
        'redirect_uris' => ['https://chatgpt.com.evil.example/callback'],
    ])->assertStatus(400)
        ->assertJsonPath('error', 'invalid_redirect_uri');

    $this->postJson('/oauth/mcp/register', [
        'client_name' => 'VS Code',
        'redirect_uris' => ['vscode://copilot/mcp-callback'],
    ])->assertOk()
        ->assertJsonPath('redirect_uris.0', 'vscode://copilot/mcp-callback');

    $this->postJson('/oauth/mcp/register', [
        'client_name' => 'Blocked Host',
        'redirect_uris' => ['https://evil.example/callback'],
    ])->assertStatus(400)
        ->assertJsonPath('error', 'invalid_redirect_uri');

    $this->postJson('/oauth/mcp/register', [
        'client_name' => 'Blocked Scheme',
        'redirect_uris' => ['cursor://mcp-callback'],
    ])->assertStatus(400)
        ->assertJsonPath('error', 'invalid_redirect_uri');
});

it('initializes and lists admin MCP tools over the HTTP endpoint for Passport-authenticated admins', function () {
    configureGithubIssueReportingForMcp();

    $admin = adminMcpUser('super_admin');

    Passport::actingAs(adminPassportUser($admin), ['mcp:use']);

    $initialize = $this->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'initialize-admin-mcp-passport',
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object) [],
            'clientInfo' => [
                'name' => 'Pest',
                'version' => '1.0.0',
            ],
        ],
    ])->assertOk();

    expect($initialize->json('result.instructions'))->toContain('institution-type nouns (`masjid`, `surau`, `madrasah`, `maahad`, `pondok`, `sekolah`, `kolej`, `universiti`) should be searched as `institutions` first')
        ->toContain('venue-type nouns (`dewan`, `auditorium`, `stadium`, `perpustakaan`, `padang`, `hotel`) should be searched as `venues` first')
        ->toContain('`spaces` are finer-grained sublocations inside institutions');

    $listTools = $this->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'list-tools-admin-mcp-passport',
        'method' => 'tools/list',
        'params' => [
            'per_page' => 50,
        ],
    ])->assertOk();

    $tools = collect($listTools->json('result.tools'))->keyBy('name');

    expect($tools->keys()->all())->toContain(
        'search',
        'fetch',
        'admin-list-resources',
        'admin-get-resource-meta',
        'admin-search-events',
        'admin-list-records',
        'admin-get-record',
        'admin-get-record-actions',
        'admin-upload-event-cover-image',
        'admin-upload-event-poster-image',
        'admin-get-write-schema',
        'admin-get-event-moderation-schema',
        'admin-get-report-triage-schema',
        'admin-get-contribution-request-review-schema',
        'admin-get-membership-application-review-schema',
        'admin-create-event',
        'admin-batch-create-events',
        'admin-update-event',
        'admin-batch-update-events',
        'admin-create-record',
        'admin-batch-create-records',
        'admin-batch-update-records',
        'admin-create-github-issue',
        'admin-moderate-event',
        'admin-triage-report',
        'admin-review-contribution-request',
        'admin-review-membership-application',
        'admin-update-record',
    )
        ->and($tools->keys()->all())->not->toContain('admin-generate-event-cover-image', 'admin-generate-event-poster-image')
        ->and($tools->keys()->all())->not->toContain('member-list-resources', 'member-list-records')
        ->and($tools->keys()->all())->not->toContain('admin-delete-record', 'admin-delete', 'admin-remove-record')
        ->and($tools->get('search')['securitySchemes'] ?? [])->toContainEqual([
            'type' => 'oauth2',
            'scopes' => ['mcp:use'],
        ])
        ->and($tools->get('fetch')['securitySchemes'] ?? [])->toContainEqual([
            'type' => 'oauth2',
            'scopes' => ['mcp:use'],
        ])
        ->and($tools->get('fetch')['description'] ?? '')->toContain('not a url or file:// resource URI')
        ->and(data_get($tools->get('fetch'), 'inputSchema.properties.id.description'))->toContain('Do not pass the document url')
        ->and(data_get($tools->get('search'), 'outputSchema.type'))->toBe('object')
        ->and(data_get($tools->get('search'), 'outputSchema.required'))->toBe(['results'])
        ->and(data_get($tools->get('search'), 'outputSchema.properties.results.type'))->toBe('array')
        ->and(data_get($tools->get('search'), 'outputSchema.properties.results.items.required'))->toBe(['id', 'title', 'url'])
        ->and(data_get($tools->get('search'), 'outputSchema.properties.results.items.properties.url.format'))->toBe('uri')
        ->and(data_get($tools->get('fetch'), 'outputSchema.type'))->toBe('object')
        ->and(data_get($tools->get('fetch'), 'outputSchema.required'))->toBe(['id', 'title', 'text', 'url', 'metadata'])
        ->and(data_get($tools->get('fetch'), 'outputSchema.properties.metadata.type'))->toBe('object')
        ->and(data_get($tools->get('fetch'), 'outputSchema.properties.metadata.required'))->toBe(['description', 'mime_type', 'resource_uri', 'relative_path', 'last_modified'])
        ->and(data_get($tools->get('fetch'), 'outputSchema.properties.metadata.properties.last_modified.format'))->toBe('date-time')
        ->and($tools->get('admin-list-resources')['annotations'] ?? [])->toMatchArray([
            'readOnlyHint' => true,
            'idempotentHint' => true,
        ]);

    $readOnlyTools = $tools->filter(fn (array $tool): bool => data_get($tool, 'annotations.readOnlyHint') === true);

    expect($readOnlyTools->isNotEmpty())->toBeTrue()
        ->and($readOnlyTools->every(fn (array $tool): bool => data_get($tool, 'annotations.destructiveHint') === false))->toBeTrue()
        ->and($readOnlyTools->every(fn (array $tool): bool => data_get($tool, 'annotations.openWorldHint') === false))->toBeTrue()
        ->and(collect((array) data_get($tools->get('admin-list-records'), 'inputSchema.properties.filters.type'))->contains('object'))->toBeTrue()
        ->and($tools->get('admin-get-write-schema')['annotations'] ?? [])->toMatchArray([
            'readOnlyHint' => true,
            'idempotentHint' => true,
            'destructiveHint' => false,
            'openWorldHint' => false,
        ])
        ->and($tools->get('admin-get-event-moderation-schema')['annotations'] ?? [])->toMatchArray([
            'readOnlyHint' => true,
            'idempotentHint' => true,
            'destructiveHint' => false,
            'openWorldHint' => false,
        ])
        ->and($tools->get('admin-create-record')['annotations'] ?? [])->toMatchArray([
            'readOnlyHint' => false,
            'idempotentHint' => false,
            'destructiveHint' => false,
            'openWorldHint' => false,
        ])
        ->and($tools->get('admin-create-event')['annotations'] ?? [])->toMatchArray([
            'readOnlyHint' => false,
            'idempotentHint' => false,
            'destructiveHint' => false,
            'openWorldHint' => false,
        ])
        ->and(data_get($tools->get('admin-create-event'), 'title'))->toBe('Create Event')
        ->and(collect((array) data_get($tools->get('admin-create-event'), 'inputSchema.required'))->contains('title'))->toBeTrue()
        ->and(collect((array) data_get($tools->get('admin-create-event'), 'inputSchema.required'))->contains('event_date'))->toBeTrue()
        ->and(collect((array) data_get($tools->get('admin-create-event'), 'inputSchema.required'))->contains('prayer_time'))->toBeTrue()
        ->and(collect((array) data_get($tools->get('admin-create-event'), 'inputSchema.required'))->contains('event_category_ids'))->toBeTrue()
        ->and(collect((array) data_get($tools->get('admin-create-event'), 'inputSchema.properties.primary_organizer_key.type'))->contains('string'))->toBeTrue()
        ->and(collect((array) data_get($tools->get('admin-create-event'), 'inputSchema.properties.institution_key.type'))->contains('string'))->toBeTrue()
        ->and(data_get($tools->get('admin-create-event'), 'inputSchema.properties.organizer_key'))->toBeNull()
        ->and(data_get($tools->get('admin-create-event'), 'inputSchema.properties.organizer_id'))->toBeNull()
        ->and(data_get($tools->get('admin-create-event'), 'inputSchema.properties.institution_id'))->toBeNull()
        ->and(collect((array) data_get($tools->get('admin-create-event'), 'inputSchema.properties.person_keys.type'))->contains('array'))->toBeTrue()
        ->and(collect((array) data_get($tools->get('admin-create-event'), 'inputSchema.properties.reference_keys.type'))->contains('array'))->toBeTrue()
        ->and(collect((array) data_get($tools->get('admin-create-event'), 'inputSchema.properties.languages.type'))->contains('array'))->toBeTrue()
        ->and((string) data_get($tools->get('admin-create-event'), 'inputSchema.properties.apply_defaults.description'))->toContain('Preview-only helper')
        ->toContain('ignored for persisted creates')
        ->and((string) data_get($tools->get('admin-update-event'), 'description'))->toContain('MCP event tool')
        ->toContain('pass [] to detach all')
        ->toContain('pass null to preserve')
        ->and((string) data_get($tools->get('admin-update-event'), 'inputSchema.properties.person_keys.description'))->toContain('Omit or pass null to preserve')
        ->toContain('Pass [] to detach all persons')
        ->and((string) data_get($tools->get('admin-batch-create-events'), 'description'))->toContain('apply_defaults is only honored together with validate_only=true')
        ->toContain('ignored for real creates')
        ->and(data_get($tools->get('admin-create-record'), 'inputSchema.properties.payload.type'))->toBe('object')
        ->and(collect((array) data_get($tools->get('admin-create-record'), 'inputSchema.required'))->contains('payload'))->toBeTrue()
        ->and(data_get($tools->get('admin-update-record'), 'inputSchema.properties.payload.type'))->toBe('object')
        ->and(collect((array) data_get($tools->get('admin-update-record'), 'inputSchema.required'))->contains('record_key'))->toBeTrue()
        ->and(collect((array) data_get($tools->get('admin-update-record'), 'inputSchema.required'))->contains('payload'))->toBeTrue()
        ->and(data_get($tools->get('admin-batch-create-records'), 'inputSchema.properties.items.items.properties.payload.type'))->toBe('object')
        ->and(data_get($tools->get('admin-batch-create-records'), 'inputSchema.properties.items.items.properties.payload.additionalProperties'))->toBeTrue()
        ->and(collect((array) data_get($tools->get('admin-batch-create-records'), 'inputSchema.properties.items.items.required'))->contains('payload'))->toBeTrue()
        ->and(data_get($tools->get('admin-batch-update-records'), 'inputSchema.properties.items.items.properties.payload.type'))->toBe('object')
        ->and(data_get($tools->get('admin-batch-update-records'), 'inputSchema.properties.items.items.properties.payload.additionalProperties'))->toBeTrue()
        ->and(collect((array) data_get($tools->get('admin-batch-update-records'), 'inputSchema.properties.items.items.required'))->contains('record_key'))->toBeTrue()
        ->and(collect((array) data_get($tools->get('admin-batch-update-records'), 'inputSchema.properties.items.items.required'))->contains('payload'))->toBeTrue()
        ->and($tools->get('admin-create-github-issue')['annotations'] ?? [])->toMatchArray([
            'readOnlyHint' => false,
            'idempotentHint' => false,
            'destructiveHint' => false,
            'openWorldHint' => true,
        ]);

    $githubIssueCategorySchema = data_get($tools->get('admin-create-github-issue'), 'inputSchema.properties.category');

    expect($githubIssueCategorySchema['enum'] ?? null)->toBe(GitHubIssueReportContract::categories())
        ->and($githubIssueCategorySchema['default'] ?? null)->toBe(GitHubIssueReportContract::DEFAULT_CATEGORY)
        ->and((string) ($githubIssueCategorySchema['description'] ?? ''))
        ->toContain('bug', 'docs_mismatch', 'proposal', 'feature_request', 'parameter_change', 'other');
});

it('rejects Passport-authenticated users without admin access on the admin MCP endpoint', function () {
    $user = User::factory()->create();

    Passport::actingAs(adminPassportUser($user), ['mcp:use']);

    $this->postJson('/mcp/admin', [])->assertForbidden();
});

it('rejects member-scoped tokens on the admin MCP endpoint even for dual-scope users', function () {
    $admin = adminMcpUser('super_admin');
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    addTestMember($institution, $admin, 'admin');

    $token = $admin->createToken('mcp-member-only', [McpTokenManager::MEMBER_ABILITY])->plainTextToken;

    $this->withToken($token)
        ->postJson('/mcp/admin', [])
        ->assertForbidden();
});

it('initializes and lists admin MCP tools over the HTTP endpoint', function () {
    configureGithubIssueReportingForMcp();

    $admin = adminMcpUser('super_admin');
    $token = $admin->createToken('mcp-http-test', [McpTokenManager::ADMIN_ABILITY])->plainTextToken;

    $initialize = $this->withToken($token)->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'initialize-admin-mcp',
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object) [],
            'clientInfo' => [
                'name' => 'Pest',
                'version' => '1.0.0',
            ],
        ],
    ])->assertOk();

    $listTools = $this->withToken($token)->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'list-tools-admin-mcp',
        'method' => 'tools/list',
        'params' => [
            'per_page' => 50,
        ],
    ])->assertOk();

    $toolNames = collect($listTools->json('result.tools'))->pluck('name')->all();

    expect($toolNames)->toContain(
        'search',
        'fetch',
        'admin-list-resources',
        'admin-get-resource-meta',
        'admin-search-events',
        'admin-list-records',
        'admin-get-record',
        'admin-get-record-actions',
        'admin-upload-event-cover-image',
        'admin-upload-event-poster-image',
        'admin-get-write-schema',
        'admin-get-event-moderation-schema',
        'admin-get-report-triage-schema',
        'admin-get-contribution-request-review-schema',
        'admin-get-membership-application-review-schema',
        'admin-create-event',
        'admin-batch-create-events',
        'admin-update-event',
        'admin-batch-update-events',
        'admin-create-record',
        'admin-create-github-issue',
        'admin-moderate-event',
        'admin-triage-report',
        'admin-review-contribution-request',
        'admin-review-membership-application',
        'admin-update-record',
    )->not->toContain('admin-generate-event-cover-image', 'admin-generate-event-poster-image')->not->toContain('admin-delete-record', 'admin-delete', 'admin-remove-record');
});

it('searches and fetches verified documentation through admin MCP tools', function () {
    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->tool(AdminDocumentationSearchTool::class, [
            'query' => 'capability matrix venues',
        ])
        ->assertOk()
        ->assertName('search')
        ->assertTitle('Search Verified Documentation')
        ->assertStructuredContent(fn ($json) => $json
            ->has('results')
            ->where('results', fn ($results): bool => collect($results)->contains(
                fn (array $result): bool => ($result['id'] ?? null) === 'docs-admin-mcp-guide'
                    && ($result['title'] ?? null) === 'ilmu360° Admin MCP Agent Guide'
                    && ($result['url'] ?? null) === 'file://docs/ilmu360_mcp_admin_agent_guide.md'
            ))
            ->etc())
        ->assertSee([
            'docs-admin-mcp-guide',
            'ilmu360° Admin MCP Agent Guide',
        ]);

    AdminServer::actingAs($admin)
        ->tool(AdminDocumentationSearchTool::class, [
            'query' => 'csv json correction duplicate check validate only chunk',
        ])
        ->assertOk()
        ->assertName('search')
        ->assertTitle('Search Verified Documentation')
        ->assertStructuredContent(fn ($json) => $json
            ->has('results')
            ->where('results', fn ($results): bool => collect($results)->contains(
                fn (array $result): bool => ($result['id'] ?? null) === 'docs-admin-event-csv-json-create-guide'
                    && ($result['title'] ?? null) === 'ilmu360° MCP CSV / JSON Event Creation Playbook'
                    && ($result['url'] ?? null) === 'file://docs/ilmu360_mcp_event_csv_json_creation_guide.md'
            ))
            ->etc())
        ->assertSee([
            'docs-admin-event-csv-json-create-guide',
            'ilmu360° MCP CSV / JSON Event Creation Playbook',
        ]);

    AdminServer::actingAs($admin)
        ->tool(AdminDocumentationFetchTool::class, [
            'id' => 'docs-admin-mcp-guide',
        ])
        ->assertOk()
        ->assertName('fetch')
        ->assertTitle('Fetch Verified Documentation Page')
        ->assertStructuredContent(fn ($json) => $json
            ->where('id', 'docs-admin-mcp-guide')
            ->where('title', 'ilmu360° Admin MCP Agent Guide')
            ->where('url', 'file://docs/ilmu360_mcp_admin_agent_guide.md')
            ->where('metadata.mime_type', 'text/markdown')
            ->where('metadata.resource_uri', 'file://docs/ilmu360_mcp_admin_agent_guide.md')
            ->where('metadata.relative_path', 'docs/ilmu360_mcp_admin_agent_guide.md')
            ->where('text', fn (string $text): bool => str_contains($text, '## MCP capability matrix'))
            ->etc())
        ->assertSee([
            'docs-admin-mcp-guide',
            '# ilmu360° Admin MCP Agent Guide',
            '## MCP capability matrix',
            'Tool-centric clients like ChatGPT and the OpenAI Responses MCP integration import tools from `tools/list`',
        ]);

    AdminServer::actingAs($admin)
        ->tool(AdminDocumentationFetchTool::class, [
            'id' => 'docs-admin-event-csv-json-create-guide',
        ])
        ->assertOk()
        ->assertName('fetch')
        ->assertTitle('Fetch Verified Documentation Page')
        ->assertStructuredContent(fn ($json) => $json
            ->where('id', 'docs-admin-event-csv-json-create-guide')
            ->where('title', 'ilmu360° MCP CSV / JSON Event Creation Playbook')
            ->where('url', 'file://docs/ilmu360_mcp_event_csv_json_creation_guide.md')
            ->where('metadata.mime_type', 'text/markdown')
            ->where('metadata.resource_uri', 'file://docs/ilmu360_mcp_event_csv_json_creation_guide.md')
            ->where('metadata.relative_path', 'docs/ilmu360_mcp_event_csv_json_creation_guide.md')
            ->where('text', fn (string $text): bool => str_contains($text, '## Source-of-truth precedence'))
            ->etc())
        ->assertSee([
            'docs-admin-event-csv-json-create-guide',
            '# ilmu360° MCP CSV / JSON Event Creation Playbook',
            '## Source-of-truth precedence',
        ]);

    AdminServer::actingAs($admin)
        ->tool(AdminDocumentationSearchTool::class, [
            'query' => 'tool examples',
        ])
        ->assertOk()
        ->assertName('search')
        ->assertTitle('Search Verified Documentation')
        ->assertStructuredContent(fn ($json) => $json
            ->has('results')
            ->where('results', fn ($results): bool => collect($results)->contains(
                fn (array $result): bool => ($result['id'] ?? null) === 'docs-mcp-tool-examples'
                    && ($result['title'] ?? null) === 'ilmu360° MCP Tool Examples'
                    && ($result['url'] ?? null) === 'file://docs/ilmu360_mcp_tool_examples.md'
            ))
            ->etc())
        ->assertSee([
            'docs-mcp-tool-examples',
            'ilmu360° MCP Tool Examples',
        ]);

    AdminServer::actingAs($admin)
        ->tool(AdminDocumentationFetchTool::class, [
            'id' => 'docs-technical-documentation',
        ])
        ->assertOk()
        ->assertName('fetch')
        ->assertTitle('Fetch Verified Documentation Page')
        ->assertStructuredContent(fn ($json) => $json
            ->where('id', 'docs-technical-documentation')
            ->where('title', 'ilmu360° Developer Technical Documentation')
            ->where('url', 'file://docs/ilmu360_technical_documentation.md')
            ->where('metadata.mime_type', 'text/markdown')
            ->where('metadata.resource_uri', 'file://docs/ilmu360_technical_documentation.md')
            ->where('metadata.relative_path', 'docs/ilmu360_technical_documentation.md')
            ->where('text', fn (string $text): bool => str_contains($text, '## 1. System Overview'))
            ->etc())
        ->assertSee([
            'docs-technical-documentation',
            '# ilmu360° Developer Technical Documentation',
            '## 1. System Overview',
        ]);
});

it('auto-injects guide on first operational call and allows the retry in the same MCP session', function () {
    $admin = adminMcpUser('super_admin');
    $token = $admin->createToken('mcp-admin-preflight-test', [McpTokenManager::ADMIN_ABILITY])->plainTextToken;

    $initialize = $this->withToken($token)->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'initialize-admin-mcp-preflight',
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object) [],
            'clientInfo' => [
                'name' => 'Pest',
                'version' => '1.0.0',
            ],
        ],
    ])->assertOk();

    $firstCall = $this->withToken($token)->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'call-admin-list-resources-first-attempt',
        'method' => 'tools/call',
        'params' => [
            'name' => 'admin-list-resources',
            'arguments' => [],
        ],
    ])->assertOk();

    expect($firstCall->json('result.isError'))->toBeFalse()
        ->and($firstCall->json('result.structuredContent.action'))->toBe('documentation_preflight_injected')
        ->and($firstCall->json('result.structuredContent.document.id'))->toBe(McpDocumentationPreflight::GUIDE_DOCUMENT_ID)
        ->and($firstCall->json('result.structuredContent.retry.tool_name'))->toBe('admin-list-resources')
        ->and($firstCall->json('result.content.0.text'))->toContain('Guide auto-loaded');

    $allowedCall = $this->withToken($token)->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'call-admin-list-resources-after-docs',
        'method' => 'tools/call',
        'params' => [
            'name' => 'admin-list-resources',
            'arguments' => [],
        ],
    ])->assertOk();

    expect($allowedCall->json('result.isError'))->toBeFalse()
        ->and($allowedCall->json('result.structuredContent.data.resources'))->toBeArray();
});

it('auto-injects guide via meta-session identity and allows the retry', function () {
    $admin = adminMcpUser('super_admin');
    $token = $admin->createToken('mcp-admin-preflight-meta-session-test', [McpTokenManager::ADMIN_ABILITY])->plainTextToken;
    $metaSessionId = 'meta-session-'.Str::lower((string) Str::uuid());

    $initialize = $this->withToken($token)->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'initialize-admin-mcp-preflight-meta-session',
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object) [],
            'clientInfo' => [
                'name' => 'Pest',
                'version' => '1.0.0',
            ],
        ],
    ])->assertOk();

    $firstCall = $this->withToken($token)->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'call-admin-list-resources-without-header-session',
        'method' => 'tools/call',
        'params' => [
            'name' => 'admin-list-resources',
            'arguments' => [],
            '_meta' => [
                'session' => [
                    'id' => $metaSessionId,
                ],
            ],
        ],
    ])->assertOk();

    expect($firstCall->json('result.isError'))->toBeFalse()
        ->and($firstCall->json('result.structuredContent.action'))->toBe('documentation_preflight_injected')
        ->and($firstCall->json('result.structuredContent.document.id'))->toBe(McpDocumentationPreflight::GUIDE_DOCUMENT_ID);

    $allowedCall = $this->withToken($token)->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'call-admin-list-resources-after-meta-session-fetch',
        'method' => 'tools/call',
        'params' => [
            'name' => 'admin-list-resources',
            'arguments' => [],
            '_meta' => [
                'session' => [
                    'id' => $metaSessionId,
                ],
            ],
        ],
    ])->assertOk();

    expect($allowedCall->json('result.isError'))->toBeFalse()
        ->and($allowedCall->json('result.structuredContent.data.resources'))->toBeArray();
});

it('auto-injects guide when no session identity is forwarded and allows the retry', function () {
    $admin = adminMcpUser('super_admin');
    $token = $admin->createToken('mcp-admin-preflight-user-fallback-test', [McpTokenManager::ADMIN_ABILITY])->plainTextToken;

    $this->withToken($token)->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'initialize-admin-mcp-preflight-user-fallback',
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object) [],
            'clientInfo' => [
                'name' => 'Pest',
                'version' => '1.0.0',
            ],
        ],
    ])->assertOk();

    $firstCall = $this->withToken($token)->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'call-admin-list-resources-without-session-identity',
        'method' => 'tools/call',
        'params' => [
            'name' => 'admin-list-resources',
            'arguments' => [],
        ],
    ])->assertOk();

    expect($firstCall->json('result.isError'))->toBeFalse()
        ->and($firstCall->json('result.structuredContent.action'))->toBe('documentation_preflight_injected')
        ->and($firstCall->json('result.structuredContent.document.id'))->toBe(McpDocumentationPreflight::GUIDE_DOCUMENT_ID);

    $allowedCall = $this->withToken($token)->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'call-admin-list-resources-after-fallback-fetch',
        'method' => 'tools/call',
        'params' => [
            'name' => 'admin-list-resources',
            'arguments' => [],
        ],
    ])->assertOk();

    expect($allowedCall->json('result.isError'))->toBeFalse()
        ->and($allowedCall->json('result.structuredContent.data.resources'))->toBeArray();
});

it('lists and reads the documentation routing prompt through the admin MCP server', function () {
    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->prompt(DocumentationToolRoutingPrompt::class, [
            'topic' => 'crud',
        ])
        ->assertOk()
        ->assertName('documentation-tool-routing')
        ->assertTitle('Documentation Tool Routing')
        ->assertSee([
            'Use the verified documentation tools like this:',
            'Before the first ilmu360 admin MCP operational tool call for runtime reads, search, lookup, listing, metadata inspection, relation traversal, write-schema discovery, preview, write, or workflow actions, ensure the verified guide is already in context.',
            'Use `fetch` first',
            'Search `institutions` first when the noun matches an institution type',
            'Topic-specific guidance for "crud":',
            'Fetch `docs-admin-mcp-guide` and focus on the MCP capability matrix, writable resource matrix, and preview sections.',
        ]);

    $token = $admin->createToken('mcp-admin-prompt-list-test', [McpTokenManager::ADMIN_ABILITY])->plainTextToken;

    $initialize = $this->withToken($token)->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'initialize-admin-mcp-prompts',
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object) [],
            'clientInfo' => [
                'name' => 'Pest',
                'version' => '1.0.0',
            ],
        ],
    ])->assertOk();

    $listPrompts = $this->withToken($token)->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'list-admin-mcp-prompts',
        'method' => 'prompts/list',
        'params' => [],
    ])->assertOk();

    $prompts = collect($listPrompts->json('result.prompts'))->keyBy('name');

    expect($prompts->keys()->all())->toContain('documentation-tool-routing')
        ->and($prompts->get('documentation-tool-routing'))->toMatchArray([
            'title' => 'Documentation Tool Routing',
            'description' => 'Short guidance for deciding when to use the verified admin documentation search and fetch tools exposed by this server, with an optional topic hint for more targeted advice.',
            'arguments' => [
                [
                    'name' => 'topic',
                    'description' => 'Optional focus area such as crud, auth, media uploads, runtime records, entity selection, search, or fetch.',
                    'required' => false,
                ],
            ],
        ]);

    $getPrompt = $this->withToken($token)->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'get-admin-mcp-prompt',
        'method' => 'prompts/get',
        'params' => [
            'name' => 'documentation-tool-routing',
            'arguments' => [
                'topic' => 'crud',
            ],
        ],
    ])->assertOk();

    expect($getPrompt->json('result.description'))->toBe('Short guidance for deciding when to use the verified admin documentation search and fetch tools exposed by this server, with an optional topic hint for more targeted advice.')
        ->and($getPrompt->json('result.messages.0.content.text'))->toContain('Before the first ilmu360 admin MCP operational tool call for runtime reads, search, lookup, listing, metadata inspection, relation traversal, write-schema discovery, preview, write, or workflow actions, ensure the verified guide is already in context.')
        ->and($getPrompt->json('result.messages.0.content.text'))->toContain('a fresh docs fetch may be skipped only when the fetched guide is already active in context')
        ->and($getPrompt->json('result.messages.0.content.text'))->toContain('Use `fetch` first')
        ->and($getPrompt->json('result.messages.0.content.text'))->toContain('Search `institutions` first when the noun matches an institution type')
        ->and($getPrompt->json('result.messages.0.content.text'))->toContain('Topic-specific guidance for "crud":')
        ->and($getPrompt->json('result.messages.0.content.text'))->toContain('Fetch `docs-admin-mcp-guide` and focus on the MCP capability matrix, writable resource matrix, and preview sections.');

    AdminServer::actingAs($admin)
        ->completion(DocumentationToolRoutingPrompt::class, 'topic', 'cr')
        ->assertOk()
        ->assertCompletionValues(['crud']);
});

it('lists and reads verified documentation resources through the admin MCP server', function () {
    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->resource(McpGuideResource::class)
        ->assertOk()
        ->assertName('docs-admin-mcp-guide')
        ->assertTitle('ilmu360° Admin MCP Agent Guide')
        ->assertSee([
            '# ilmu360° Admin MCP Agent Guide',
            'Verified Documentation Resource',
            '## MCP capability matrix',
            '## Writable resource matrix',
            '## Entity selection heuristics for record search',
            '## Quick search playbook',
            'Current structurally write-capable admin resources include:',
            '- `venues`',
        ]);

    $token = $admin->createToken('mcp-admin-resource-list-test', [McpTokenManager::ADMIN_ABILITY])->plainTextToken;

    $initialize = $this->withToken($token)->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'initialize-admin-mcp-resources',
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object) [],
            'clientInfo' => [
                'name' => 'Pest',
                'version' => '1.0.0',
            ],
        ],
    ])->assertOk();

    $listResources = $this->withToken($token)->postJson('/mcp/admin', [
        'jsonrpc' => '2.0',
        'id' => 'list-admin-mcp-resources',
        'method' => 'resources/list',
        'params' => [],
    ])->assertOk();

    $resources = collect($listResources->json('result.resources'))->keyBy('name');

    expect($resources->keys()->all())->toContain('docs-admin-mcp-guide')
        ->and($resources->keys()->all())->not->toContain('docs-crud-capability-matrix')
        ->and($resources->get('docs-admin-mcp-guide'))->toMatchArray([
            'uri' => 'file://docs/ilmu360_mcp_admin_agent_guide.md',
            'mimeType' => 'text/markdown',
        ]);
});
