<?php

use App\Features\Ai\Actions\DeleteAiModelPricingsAction;
use App\Features\Ai\EntryPoints\Filament\Resources\AiModelPricings\Tables\AiModelPricingsTable;
use App\Features\Ai\EntryPoints\Filament\Resources\AiUsageLogs\Pages\ListAiUsageLogs;
use App\Features\Ai\EntryPoints\Filament\Resources\AiUsageLogs\Tables\AiUsageLogsTable;
use App\Features\Ai\Models\AiModelPricing;
use App\Features\Ai\Models\AiUsageLog;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Gateway\Gateway;
use Laravel\Ai\Contracts\Providers\EmbeddingProvider;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\EmbeddingsGenerated;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Laravel\Ai\Providers\Provider;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Responses\EmbeddingsResponse;
use Livewire\Livewire;

it('records token usage and cost for prompted agents using pricing catalog', function () {
    config()->set('ai.usage_tracking.enabled', true);

    $pricing = AiModelPricing::query()->create([
        'provider' => 'openai',
        'model_pattern' => 'gpt-test',
        'operation' => 'agent_prompt',
        'currency' => 'USD',
        'input_per_million' => 2.0,
        'output_per_million' => 6.0,
        'cache_write_input_per_million' => 1.0,
        'cache_read_input_per_million' => 0.5,
        'reasoning_per_million' => 3.0,
        'status' => 'active',
        'priority' => 10,
    ]);

    $agent = Mockery::mock(Agent::class);
    $provider = Mockery::mock(TextProvider::class);

    $prompt = new AgentPrompt(
        agent: $agent,
        prompt: 'Extract all details from this event poster.',
        attachments: [],
        provider: $provider,
        model: 'gpt-test',
    );

    $response = new AgentResponse(
        invocationId: 'inv-agent-1',
        text: 'Structured output',
        usage: new TextUsage(
            inputTokens: 1150,
            outputTokens: 525,
            cacheReadInputTokens: 50,
            cacheWriteInputTokens: 100,
            reasoningTokens: 25,
        ),
        meta: new Meta(provider: 'openai', model: 'gpt-test'),
    );

    event(new AgentPrompted(
        invocationId: 'inv-agent-1',
        prompt: $prompt,
        response: $response,
    ));

    $usageLog = AiUsageLog::query()->sole();

    expect($usageLog->operation)->toBe('agent_prompt')
        ->and($usageLog->provider)->toBe('openai')
        ->and($usageLog->model)->toBe('gpt-test')
        ->and($usageLog->input_tokens)->toBe(1000)
        ->and($usageLog->output_tokens)->toBe(500)
        ->and($usageLog->cache_write_input_tokens)->toBe(100)
        ->and($usageLog->cache_read_input_tokens)->toBe(50)
        ->and($usageLog->reasoning_tokens)->toBe(25)
        ->and($usageLog->total_tokens)->toBe(1675)
        ->and($usageLog->currency)->toBe('USD')
        ->and($usageLog->cost_usd)->toBe('0.00520000')
        ->and($usageLog->meta)->toMatchArray([
            'event_class' => AgentPrompted::class,
            'attachments_count' => 0,
            'cost_source' => 'pricing_catalog',
            'pricing_id' => $pricing->id,
            'has_usage_data' => true,
        ])
        ->and($usageLog->meta['usage_payload'])->toMatchArray([
            'input_tokens' => 1150,
            'output_tokens' => 525,
            'cache_read_input_tokens' => 50,
            'cache_write_input_tokens' => 100,
            'reasoning_tokens' => 25,
        ]);
});

it('prefers tier-specific pricing when model includes a tier suffix', function () {
    config()->set('ai.usage_tracking.enabled', true);

    $defaultPricing = AiModelPricing::query()->create([
        'provider' => 'openrouter',
        'model_pattern' => 'deepseek/deepseek-chat-v3-0324*',
        'operation' => 'agent_prompt',
        'tier' => '*',
        'currency' => 'USD',
        'input_per_million' => 5.0,
        'output_per_million' => 10.0,
        'status' => 'active',
        'priority' => 50,
    ]);

    $freeTierPricing = AiModelPricing::query()->create([
        'provider' => 'openrouter',
        'model_pattern' => 'deepseek/deepseek-chat-v3-0324*',
        'operation' => 'agent_prompt',
        'tier' => 'free',
        'currency' => 'USD',
        'input_per_million' => 0.8,
        'output_per_million' => 1.2,
        'status' => 'active',
        'priority' => 10,
    ]);

    $agent = Mockery::mock(Agent::class);
    $provider = Mockery::mock(TextProvider::class);

    $prompt = new AgentPrompt(
        agent: $agent,
        prompt: 'Summarize this event',
        attachments: [],
        provider: $provider,
        model: 'deepseek/deepseek-chat-v3-0324:free',
    );

    $response = new AgentResponse(
        invocationId: 'inv-tier-1',
        text: 'Summary',
        usage: new TextUsage(
            inputTokens: 1000,
            outputTokens: 500,
        ),
        meta: new Meta(provider: 'openrouter', model: 'deepseek/deepseek-chat-v3-0324:free'),
    );

    event(new AgentPrompted(
        invocationId: 'inv-tier-1',
        prompt: $prompt,
        response: $response,
    ));

    $usageLog = AiUsageLog::query()->sole();

    expect($usageLog->cost_usd)->toBe('0.00140000')
        ->and($usageLog->meta)->toMatchArray([
            'cost_source' => 'pricing_catalog',
            'detected_tier' => 'free',
            'pricing_id' => $freeTierPricing->id,
        ])
        ->and($usageLog->meta['pricing_id'])->not->toBe($defaultPricing->id);
});

it('records embedding usage even when pricing is not configured', function () {
    config()->set('ai.usage_tracking.enabled', true);

    $gateway = Mockery::mock(Gateway::class);
    $eventsDispatcher = app('events');

    $provider = new class($gateway, ['name' => 'openai', 'driver' => 'openai', 'key' => 'test-key'], $eventsDispatcher) extends Provider {};

    $prompt = new EmbeddingsPrompt(
        inputs: ['majlis ilmu', 'kelas daurah'],
        dimensions: 1536,
        provider: Mockery::mock(EmbeddingProvider::class),
        model: 'text-embedding-test',
    );

    $response = new EmbeddingsResponse(
        embeddings: [[0.1, 0.2, 0.3], [0.4, 0.5, 0.6]],
        usage: new Usage(inputTokens: 321),
        meta: new Meta(provider: 'openai', model: 'text-embedding-test'),
    );

    event(new EmbeddingsGenerated(
        invocationId: 'inv-embed-1',
        provider: $provider,
        model: 'text-embedding-test',
        prompt: $prompt,
        response: $response,
    ));

    $usageLog = AiUsageLog::query()->sole();

    expect($usageLog->operation)->toBe('embeddings_generation')
        ->and($usageLog->provider)->toBe('openai')
        ->and($usageLog->model)->toBe('text-embedding-test')
        ->and($usageLog->input_tokens)->toBe(321)
        ->and($usageLog->output_tokens)->toBe(0)
        ->and($usageLog->total_tokens)->toBe(321)
        ->and($usageLog->cost_usd)->toBeNull()
        ->and($usageLog->meta)->toMatchArray([
            'event_class' => EmbeddingsGenerated::class,
            'inputs_count' => 2,
            'dimensions' => 1536,
            'cost_unavailable_reason' => 'pricing_not_configured',
            'detected_tier' => null,
            'has_usage_data' => true,
        ]);
});

it('does not record usage logs when ai usage tracking is disabled', function () {
    config()->set('ai.usage_tracking.enabled', false);

    $agent = Mockery::mock(Agent::class);
    $provider = Mockery::mock(TextProvider::class);

    $prompt = new AgentPrompt(
        agent: $agent,
        prompt: 'Summarize this event data.',
        attachments: [],
        provider: $provider,
        model: 'gpt-test',
    );

    $response = new AgentResponse(
        invocationId: 'inv-agent-2',
        text: 'Summary',
        usage: new TextUsage(inputTokens: 50, outputTokens: 20),
        meta: new Meta(provider: 'openai', model: 'gpt-test'),
    );

    event(new AgentPrompted(
        invocationId: 'inv-agent-2',
        prompt: $prompt,
        response: $response,
    ));

    expect(AiUsageLog::query()->count())->toBe(0);
});

it('loads the accounts for the AI usage log user column in one query', function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    Filament::setCurrentPanel('admin');

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');
    $accounts = User::factory()->count(2)->create();

    foreach ($accounts as $account) {
        AiUsageLog::query()->create([
            'invocation_id' => 'inv-'.$account->getKey(),
            'operation' => 'agent_prompt',
            'user_id' => $account->getKey(),
        ]);
    }

    $table = Livewire::actingAs($administrator)->test(ListAiUsageLogs::class)->call('loadTable');
    $columns = collect($table->get('tableColumns'))
        ->map(function (array $column): array {
            if ($column['label'] === 'User') {
                $column['isToggled'] = true;
            }

            return $column;
        })
        ->all();

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $table->call('applyTableColumnManager', $columns)->assertSee($accounts->pluck('email')->all());

        $accountIds = $accounts->modelKeys();
        $accountQueries = collect(DB::getQueryLog())->filter(
            fn (array $query): bool => in_array($accountIds[0], $query['bindings'], true)
                || in_array($accountIds[1], $query['bindings'], true),
        );

        expect($accountQueries)->toHaveCount(1);
    } finally {
        DB::disableQueryLog();
    }
});

it('memoizes each AI usage filter independently within a request', function (): void {
    AiUsageLog::query()->create([
        'invocation_id' => 'filter-usage',
        'operation' => 'agent_prompt',
        'provider' => 'openai',
        'model' => 'gpt-test',
    ]);

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        for ($iteration = 0; $iteration < 2; $iteration++) {
            expect(AiUsageLogsTable::filterOptions('operation'))->toBe(['agent_prompt' => 'Agent Prompt'])
                ->and(AiUsageLogsTable::filterOptions('provider'))->toBe(['openai' => 'openai'])
                ->and(AiUsageLogsTable::filterOptions('model'))->toBe(['gpt-test' => 'gpt-test']);
        }

        expect(DB::getQueryLog())->toHaveCount(3);
    } finally {
        DB::disableQueryLog();
    }
});

it('does not settle a partial price when a consumed token bucket is unpriced', function (): void {
    AiModelPricing::query()->create([
        'provider' => 'openai',
        'model_pattern' => 'partial-price-test',
        'operation' => 'agent_prompt',
        'currency' => 'USD',
        'input_per_million' => 2.0,
        'status' => 'active',
        'priority' => 10,
    ]);

    $resolution = app(App\Features\Ai\Services\AiCostResolver::class)->resolve(
        'agent_prompt',
        'openai',
        'partial-price-test',
        [
            'input_tokens' => 100,
            'output_tokens' => 100,
            'cache_write_input_tokens' => null,
            'cache_read_input_tokens' => null,
            'reasoning_tokens' => null,
        ],
    );

    expect($resolution['cost_usd'])->toBeNull();
});

it('does not interpret non-USD pricing as USD or settle invalid charges', function (): void {
    $resolver = app(App\Features\Ai\Services\AiCostResolver::class);
    $tokens = [
        'input_tokens' => 100,
        'output_tokens' => 100,
        'cache_write_input_tokens' => null,
        'cache_read_input_tokens' => null,
        'reasoning_tokens' => null,
    ];

    AiModelPricing::query()->create([
        'provider' => 'openai',
        'model_pattern' => 'currency-price-test',
        'operation' => 'agent_prompt',
        'currency' => 'MYR',
        'input_per_million' => 2.0,
        'output_per_million' => 6.0,
        'status' => 'active',
    ]);

    expect($resolver->resolve('agent_prompt', 'openai', 'currency-price-test', $tokens)['cost_usd'])->toBeNull()
        ->and($resolver->resolve('agent_prompt', 'openai', 'currency-price-test', $tokens, ['cost' => -1])['cost_usd'])->toBeNull();

    AiModelPricing::query()->create([
        'provider' => 'openai',
        'model_pattern' => 'currency-price-test',
        'operation' => 'agent_prompt',
        'currency' => 'USD',
        'input_per_million' => 2.0,
        'output_per_million' => 6.0,
        'per_request' => -0.0001,
        'status' => 'active',
    ]);

    expect($resolver->resolve('agent_prompt', 'openai', 'currency-price-test', $tokens)['cost_usd'])->toBeNull();

    AiModelPricing::query()->where('model_pattern', 'currency-price-test')->where('currency', 'USD')->update(['per_request' => 0]);

    expect($resolver->resolve('agent_prompt', 'openai', 'currency-price-test', $tokens)['cost_usd'])->toBe(0.0008);
});

it('memoizes each AI pricing filter independently within a request', function (): void {
    foreach (['gpt-one', 'gpt-two'] as $model) {
        AiModelPricing::query()->create([
            'provider' => 'openai',
            'model_pattern' => $model,
            'operation' => 'agent_prompt',
            'currency' => 'USD',
            'status' => 'active',
            'priority' => 10,
        ]);
    }

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        for ($iteration = 0; $iteration < 2; $iteration++) {
            expect(AiModelPricingsTable::filterOptions('provider'))->toBe(['openai' => 'openai'])
                ->and(AiModelPricingsTable::filterOptions('operation'))->toBe(['agent_prompt' => 'Agent Prompt']);
        }

        expect(DB::getQueryLog())->toHaveCount(2);
    } finally {
        DB::disableQueryLog();
    }
});

it('deletes only selected AI pricing records across bounded batches', function (): void {
    $ids = [];

    for ($i = 0; $i < 501; $i++) {
        $ids[] = (string) AiModelPricing::query()->create([
            'model_pattern' => 'bulk-delete-'.$i,
        ])->getKey();
    }

    $other = AiModelPricing::query()->create(['model_pattern' => 'unselected']);

    app(DeleteAiModelPricingsAction::class)->handle([...$ids, $ids[0], 'invalid-uuid']);

    expect(AiModelPricing::query()->whereKey($ids)->exists())->toBeFalse();
    $this->assertModelExists($other);
});

it('ignores unrelated dirty attributes when updating a pricing snapshot', function (): void {
    $pricing = AiModelPricing::query()->create(['model_pattern' => 'original', 'notes' => 'original note']);
    AiModelPricing::query()->whereKey($pricing->getKey())->update(['notes' => 'current note']);
    $pricing->notes = 'stale local change';

    $updated = app(App\Features\Ai\Actions\UpdateAiModelPricingAction::class)->handle($pricing, ['model_pattern' => 'updated']);

    expect($updated->model_pattern)->toBe('updated')
        ->and($updated->notes)->toBe('current note');
});

it('does not report vetoed pricing writes as successful', function (): void {
    $pricing = AiModelPricing::query()->create(['model_pattern' => 'original']);
    AiModelPricing::saving(static fn (): bool => false);
    AiModelPricing::deleting(static fn (): bool => false);

    expect(fn () => app(App\Features\Ai\Actions\CreateAiModelPricingAction::class)->handle(['model_pattern' => 'new']))->toThrow(RuntimeException::class, 'not created')
        ->and(fn () => app(App\Features\Ai\Actions\UpdateAiModelPricingAction::class)->handle($pricing, ['model_pattern' => 'updated']))->toThrow(RuntimeException::class, 'not updated')
        ->and(fn () => app(App\Features\Ai\Actions\DeleteAiModelPricingAction::class)->handle($pricing))->toThrow(RuntimeException::class, 'not deleted')
        ->and($pricing->refresh()->model_pattern)->toBe('original');
});
