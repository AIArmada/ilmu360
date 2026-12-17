<?php

use App\Models\User;
use Composer\InstalledVersions;
use GuzzleHttp\Psr7\HttpFactory;
use Http\Discovery\Psr17FactoryDiscovery;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use Laravel\Mcp\Server\McpServiceProvider;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\PassportServiceProvider;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

it('boots Passport and MCP auth providers for connector routes', function (): void {
    expect(app()->providerIsLoaded(PassportServiceProvider::class))->toBeTrue()
        ->and(app()->providerIsLoaded(McpServiceProvider::class))->toBeTrue()
        ->and(Route::has('passport.authorizations.authorize'))->toBeTrue()
        ->and(Route::has('passport.token'))->toBeTrue()
        ->and(Route::has('mcp.oauth.authorization-server.nested'))->toBeTrue()
        ->and(Route::has('mcp.oauth.protected-resource.nested'))->toBeTrue();
});

it('discovers native PSR-17 factories for Passport OAuth requests and responses', function (): void {
    $serverRequests = Psr17FactoryDiscovery::findServerRequestFactory();
    $responses = Psr17FactoryDiscovery::findResponseFactory();
    $streams = Psr17FactoryDiscovery::findStreamFactory();

    expect($serverRequests)->toBeInstanceOf(ServerRequestFactoryInterface::class)
        ->and($responses)->toBeInstanceOf(ResponseFactoryInterface::class)
        ->and($streams)->toBeInstanceOf(StreamFactoryInterface::class)
        ->and(InstalledVersions::isInstalled('http-interop/http-factory-guzzle'))->toBeFalse();

    $native = new HttpFactory;

    expect($native)->toBeInstanceOf(ServerRequestFactoryInterface::class)
        ->and($native)->toBeInstanceOf(ResponseFactoryInterface::class)
        ->and($native)->toBeInstanceOf(StreamFactoryInterface::class)
        ->and($native->createServerRequest('POST', 'https://ilmu360.test/oauth/token')->getMethod())->toBe('POST')
        ->and($native->createResponse(200)->getStatusCode())->toBe(200);

    $request = $serverRequests->createServerRequest('POST', 'https://ilmu360.test/oauth/token')
        ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
        ->withBody($streams->createStream('grant_type=authorization_code'));
    $response = $responses->createResponse(200)
        ->withHeader('Content-Type', 'application/json')
        ->withBody($streams->createStream('{"token_type":"Bearer"}'));

    expect($request->getMethod())->toBe('POST')
        ->and($request->getUri()->getPath())->toBe('/oauth/token')
        ->and((string) $request->getBody())->toBe('grant_type=authorization_code')
        ->and($response->getStatusCode())->toBe(200)
        ->and((string) $response->getBody())->toBe('{"token_type":"Bearer"}');
});

it('registers MCP OAuth clients without using Passport schema introspection', function (): void {
    config()->set('mcp.redirect_domains', [
        'https://ilmu360.test',
        'https://chatgpt.com',
        'http://localhost',
    ]);

    config()->set('mcp.custom_schemes', ['vscode']);

    $this->instance(ClientRepository::class, new class extends ClientRepository
    {
        public function createAuthorizationCodeGrantClient(
            string $name,
            array $redirectUris,
            bool $confidential = true,
            ?Authenticatable $user = null,
            bool $enableDeviceFlow = false
        ): Client {
            throw new RuntimeException('ClientRepository should not be used by MCP registration.');
        }
    });

    $response = $this->postJson('/oauth/mcp/register', [
        'client_name' => 'ChatGPT',
        'redirect_uris' => ['https://chatgpt.com/connector/oauth/callback-123'],
    ]);

    $response->assertOk()
        ->assertJsonPath('scope', 'mcp:use')
        ->assertJsonPath('token_endpoint_auth_method', 'none');

    $clientId = $response->json('client_id');

    expect($clientId)->toBeString()->not->toBeEmpty();

    $this->assertDatabaseHas('oauth_clients', [
        'id' => $clientId,
        'name' => 'ChatGPT',
        'revoked' => false,
    ]);
});

it('renders the Passport authorization screen for a registered MCP client', function (): void {
    config()->set('mcp.redirect_domains', [
        'https://ilmu360.test',
        'https://chatgpt.com',
        'http://localhost',
    ]);

    $user = User::factory()->create();
    $this->actingAs($user);

    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient(
        'ChatGPT',
        ['https://chatgpt.com/connector/oauth/callback-123'],
        true,
        null,
        false,
    );

    $response = $this->get('/oauth/authorize?client_id='.$client->id.'&redirect_uri='.urlencode('https://chatgpt.com/connector/oauth/callback-123').'&response_type=code&scope=mcp:use&state=test-state');

    $response->assertOk();
});

it('rejects invalid or oversized redirect URI registrations without persisting clients', function (array $redirectUris): void {
    config()->set('mcp.redirect_domains', ['https://chatgpt.com', 'http://localhost']);

    $before = Client::query()->count();

    $this->postJson('/oauth/mcp/register', [
        'client_name' => 'Invalid redirect registration',
        'redirect_uris' => $redirectUris,
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');

    expect(Client::query()->count())->toBe($before);
})->with([
    'too many redirects' => [array_map(static fn (int $index): string => 'https://chatgpt.com/callback/'.$index, range(1, 21))],
    'oversized redirect' => [['https://chatgpt.com/'.str_repeat('a', 2048)]],
    'duplicate redirect' => [['https://chatgpt.com/callback', 'https://chatgpt.com/callback']],
    'fragment' => [['https://chatgpt.com/callback#fragment']],
    'userinfo' => [['https://user@chatgpt.com/callback']],
    'non-list' => [['callback' => 'https://chatgpt.com/callback']],
]);

it('limits OAuth registration attempts by network identity before allocating clients', function (): void {
    config()->set('mcp.rate_limits.oauth_registration', 2);
    config()->set('mcp.redirect_domains', ['https://chatgpt.com']);
    $payload = ['client_name' => 'Connector', 'redirect_uris' => ['https://chatgpt.com/callback']];
    $before = Client::query()->count();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);
    $this->postJson('/oauth/mcp/register', $payload)->assertOk();
    $this->postJson('/oauth/mcp/register', $payload)->assertOk();
    $this->postJson('/oauth/mcp/register', $payload)
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertJsonPath('error', 'temporarily_unavailable');

    expect(Client::query()->count())->toBe($before + 2);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.11']);
    $this->postJson('/oauth/mcp/register', $payload)->assertOk();
    $this->travel(61)->seconds();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);
    $this->postJson('/oauth/mcp/register', $payload)->assertOk();
    expect(Client::query()->count())->toBe($before + 4);
});

it('returns a retryable error when the OAuth registration budget lock times out', function (): void {
    $ip = '203.0.113.19';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $store = config('cache.limiter');
    $lock = Cache::store(is_string($store) ? $store : null)->lock('mcp-oauth-register:'.hash('sha256', $ip).':lock', 10);
    expect($lock->get())->toBeTrue();
    $before = Client::query()->count();

    try {
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);

        $this->postJson('/oauth/mcp/register', [
            'client_name' => 'Connector',
            'redirect_uris' => ['https://chatgpt.com/callback'],
        ])->assertStatus(503)
            ->assertHeader('Retry-After', '3')
            ->assertJsonPath('error', 'temporarily_unavailable');

        expect(Client::query()->count())->toBe($before);
    } finally {
        Sleep::fake(false);
        $this->travelBack();
        $lock->release();
    }
});
