<?php

use App\Features\Ai\Api\AiBudget;
use App\Features\Ai\Models\AiUsageLog;

it('allows low-cost AI work within the monthly budget', function () {
    config()->set('ai.budget.monthly_limit_usd', 100.0);
    config()->set('ai.budget.privileged_approval_threshold_usd', 10.0);

    $decision = app(AiBudget::class)->decide('embeddings_generation', 'openai', 'text-embedding-3-small', 1.25);

    expect($decision->decision)->toBe('allow')
        ->and($decision->reasonCode)->toBe('within_budget');
});

it('requires privileged approval for expensive work', function () {
    $decision = app(AiBudget::class)->decide('image_generation', 'openai', 'gpt-image-2', 12.0);

    expect($decision->decision)->toBe('privileged_approval')
        ->and($decision->reasonCode)->toBe('cost_requires_privileged_approval');
});

it('allows expensive work when the caller has privileged approval', function () {
    $decision = app(AiBudget::class)->decide('image_generation', 'openai', 'gpt-image-2', 12.0, actorIsPrivileged: true);

    expect($decision->decision)->toBe('allow')
        ->and($decision->reasonCode)->toBe('within_budget');
});

it('denies work that would exceed the monthly budget', function () {
    config()->set('ai.budget.monthly_limit_usd', 10.0);

    AiUsageLog::query()->create([
        'invocation_id' => 'budget-test-existing',
        'operation' => 'image_generation',
        'provider' => 'openai',
        'model' => 'gpt-image-2',
        'cost_usd' => 9.50,
        'currency' => 'USD',
    ]);

    $decision = app(AiBudget::class)->decide('image_generation', 'openai', 'gpt-image-2', 1.0);

    expect($decision->decision)->toBe('deny')
        ->and($decision->reasonCode)->toBe('monthly_budget_exceeded');
});

it('defers non-finite AI cost estimates', function (): void {
    expect(app(AiBudget::class)->decide('agent_prompt', 'openai', 'test', INF)->decision)->toBe('defer')
        ->and(app(AiBudget::class)->decide('agent_prompt', 'openai', 'test', NAN)->decision)->toBe('defer');
});

it('retains uncertain reservations and prevents a second call from overspending', function (): void {
    config()->set('ai.budget.monthly_limit_usd', 1.0);
    $budget = app(AiBudget::class);

    expect(fn () => $budget->execute('event_media_extraction', 'openai', 'test', 0.75, function (): never {
        throw new RuntimeException('provider connection interrupted');
    }))->toThrow(RuntimeException::class, 'provider connection interrupted');

    expect($budget->decide('event_media_extraction', 'openai', 'test', 0.5)->decision)->toBe('deny');

    $this->travel(2)->months();

    expect($budget->decide('event_media_extraction', 'openai', 'test', 0.5)->decision)->toBe('deny');
});

it('settles a confirmed charge once and avoids counting the usage log twice', function (): void {
    config()->set('ai.budget.monthly_limit_usd', 1.0);
    $budget = app(AiBudget::class);
    $context = app(\App\Features\Ai\Services\AiBudgetReservationContext::class);
    $reservations = app(\App\Features\Ai\Actions\ManageAiBudgetReservationAction::class);

    $budget->execute('event_media_extraction', 'openai', 'test', 0.75, function () use ($context, $reservations): void {
        $id = $context->current();
        expect($id)->not->toBeNull();

        AiUsageLog::query()->create([
            'invocation_id' => 'budget-settlement-test',
            'operation' => 'agent_prompt',
            'provider' => 'openai',
            'model' => 'test',
            'cost_usd' => 0.25,
            'currency' => 'USD',
        ]);

        $reservations->recordInvocation((string) $id, 'budget-settlement-test', 0.25);
        $reservations->recordInvocation((string) $id, 'budget-settlement-test', 0.25);
    });

    expect($context->current())->toBeNull()
        ->and($budget->decide('event_media_extraction', 'openai', 'test', 0.7)->decision)->toBe('allow')
        ->and($budget->decide('event_media_extraction', 'openai', 'test', 0.8)->decision)->toBe('deny');
});
