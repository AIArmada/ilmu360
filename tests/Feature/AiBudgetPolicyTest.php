<?php

use App\Features\Ai\Actions\ManageAiUsageAccountLifecycleAction;
use App\Features\Ai\Api\AiBudget;
use App\Features\Ai\Contributors\AiAccountLifecycleContributor;
use App\Features\Ai\Models\AiUsageLog;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\RealDriverFixture;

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

it('rejects invalid monthly budget and approval threshold configuration before reserving', function (): void {
    $budget = app(AiBudget::class);

    foreach ([null, false, 'invalid', -1, INF, NAN, '1e999'] as $invalid) {
        config()->set('ai.budget.monthly_limit_usd', $invalid);
        config()->set('ai.budget.privileged_approval_threshold_usd', 10.0);

        expect($budget->decide('agent_prompt', 'openai', 'test', 0.0)->reasonCode)->toBe('invalid_monthly_budget');

        config()->set('ai.budget.monthly_limit_usd', 100.0);
        config()->set('ai.budget.privileged_approval_threshold_usd', $invalid);

        expect($budget->decide('agent_prompt', 'openai', 'test', 1.0, actorIsPrivileged: true)->reasonCode)
            ->toBe('invalid_privileged_approval_threshold')
            ->and(fn () => $budget->execute('agent_prompt', 'openai', 'test', 1.0, static fn (): never => throw new LogicException('Provider must not be called.')))
            ->toThrow(RuntimeException::class, 'invalid_privileged_approval_threshold');
    }

    expect(DB::table('ai_budget_reservations')->count())->toBe(0);
});

it('accepts numeric environment values and checks the reserved exposure against the approval threshold', function (): void {
    config()->set('ai.budget.monthly_limit_usd', '100.00');
    config()->set('ai.budget.privileged_approval_threshold_usd', '0.000000015');

    $budget = app(AiBudget::class);

    expect($budget->decide('agent_prompt', 'openai', 'test', 0.00000001)->decision)->toBe('allow')
        ->and($budget->decide('agent_prompt', 'openai', 'test', 0.000000014)->decision)->toBe('privileged_approval');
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
    }))->toThrow(RuntimeException::class, 'provider connection interrupted')
        ->and($budget->decide('event_media_extraction', 'openai', 'test', 0.5)->decision)->toBe('deny');

    $this->travel(2)->months();

    expect($budget->decide('event_media_extraction', 'openai', 'test', 0.5)->decision)->toBe('deny');
});

it('settles a confirmed charge once and avoids counting the usage log twice', function (): void {
    config()->set('ai.budget.monthly_limit_usd', 1.0);
    $budget = app(AiBudget::class);
    $context = app(App\Features\Ai\Services\AiBudgetReservationContext::class);
    $reservations = app(App\Features\Ai\Actions\ManageAiBudgetReservationAction::class);

    $budget->execute('event_media_extraction', 'openai', 'test', 0.75, function () use ($context, $reservations): void {
        $id = $context->current();
        expect($id)->not->toBeNull();

        $record = static function (): float {
            AiUsageLog::query()->firstOrCreate(['invocation_id' => 'budget-settlement-test'], [
                'operation' => 'agent_prompt',
                'provider' => 'openai',
                'model' => 'test',
                'cost_usd' => 0.25,
                'currency' => 'USD',
            ]);

            return 0.25;
        };

        $reservations->recordInvocation((string) $id, 'budget-settlement-test', 'resp_budget_settlement', $record);
        $reservations->recordInvocation((string) $id, 'budget-settlement-test', 'resp_budget_settlement', $record);
    });

    expect($context->current())->toBeNull()
        ->and($budget->decide('event_media_extraction', 'openai', 'test', 0.7)->decision)->toBe('allow')
        ->and($budget->decide('event_media_extraction', 'openai', 'test', 0.8)->decision)->toBe('deny');
});

it('keeps usage and reservation settlement atomic when recording fails', function (): void {
    $budget = app(AiBudget::class);
    $context = app(App\Features\Ai\Services\AiBudgetReservationContext::class);
    $reservations = app(App\Features\Ai\Actions\ManageAiBudgetReservationAction::class);

    expect(fn () => $budget->execute('event_media_extraction', 'openai', 'test', 0.75, function () use ($context, $reservations): void {
        $reservations->recordInvocation($context->current(), 'interrupted-usage', null, static function (): never {
            AiUsageLog::query()->create([
                'invocation_id' => 'interrupted-usage',
                'operation' => 'agent_prompt',
                'cost_usd' => 0.25,
                'currency' => 'USD',
            ]);
            throw new RuntimeException('recording interrupted');
        });
    }))->toThrow(RuntimeException::class, 'recording interrupted')
        ->and(AiUsageLog::query()->where('invocation_id', 'interrupted-usage')->exists())->toBeFalse()
        ->and(DB::table('ai_budget_reservations')->whereNull('settled_at')->count())->toBe(1);
});

it('reconciles only confirmed unique provider evidence and retains unresolved reservations', function (): void {
    config()->set('ai.budget.monthly_limit_usd', 2.0);
    $budget = app(AiBudget::class);
    $context = app(App\Features\Ai\Services\AiBudgetReservationContext::class);
    $reservations = app(App\Features\Ai\Actions\ManageAiBudgetReservationAction::class);
    $actor = App\Models\User::factory()->create();
    $first = $budget->execute('event_media_extraction', 'openai', 'test', 0.75, fn () => $context->current());
    $second = $budget->execute('event_media_extraction', 'openai', 'test', 0.75, fn () => $context->current());

    expect(fn () => $reservations->reconcile((string) $first, 'wrong-provider', 'receipt-1', 0.25, (string) $actor->getKey()))
        ->toThrow(InvalidArgumentException::class);

    $reservations->reconcile((string) $first, 'openai', 'receipt-1', 0.25, (string) $actor->getKey());
    $reservations->reconcile((string) $first, 'openai', 'receipt-1', 0.25, (string) $actor->getKey());

    expect(fn () => $reservations->reconcile((string) $second, 'openai', 'receipt-1', 0.0, (string) $actor->getKey()))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $reservations->reconcile((string) $first, 'openai', 'receipt-1', 0.0, (string) $actor->getKey()))
        ->toThrow(InvalidArgumentException::class)
        ->and($budget->decide('event_media_extraction', 'openai', 'test', 1.0)->decision)->toBe('allow')
        ->and($budget->decide('event_media_extraction', 'openai', 'test', 1.01)->decision)->toBe('deny');
});

it('refuses budgets denominated in a different currency', function (): void {
    config()->set('ai.usage_tracking.currency', 'MYR');

    expect(app(AiBudget::class)->decide('agent_prompt', 'openai', 'test', 0.5)->reasonCode)->toBe('unsupported_budget_currency');
});

it('rejects nested reservations before creating another financial obligation', function (): void {
    $budget = app(AiBudget::class);

    $budget->execute('agent_prompt', 'openai', 'test', 0.5, function () use ($budget): void {
        expect(fn () => $budget->execute('agent_prompt', 'openai', 'test', 0.5, fn () => null))
            ->toThrow(RuntimeException::class, 'Nested AI budget reservations are not supported.');
    });

    expect(DB::table('ai_budget_reservations')->count())->toBe(1);
});

it('links a late invocation to the same manually reconciled provider response without double charging', function (): void {
    config()->set('ai.budget.monthly_limit_usd', 1.0);
    $budget = app(AiBudget::class);
    $context = app(App\Features\Ai\Services\AiBudgetReservationContext::class);
    $reservations = app(App\Features\Ai\Actions\ManageAiBudgetReservationAction::class);
    $actor = App\Models\User::factory()->create();
    $id = (string) $budget->execute('event_media_extraction', 'openai', 'test', 0.75, fn () => $context->current());

    $reservations->reconcile($id, 'openai', 'resp_late', 0.25, (string) $actor->getKey());
    $reservations->recordInvocation($id, 'late-usage', 'resp_late', static function (): float {
        AiUsageLog::query()->firstOrCreate(['invocation_id' => 'late-usage'], [
            'operation' => 'agent_prompt',
            'provider' => 'openai',
            'cost_usd' => 0.25,
            'currency' => 'USD',
        ]);

        return 0.25;
    });

    expect(DB::table('ai_budget_reservations')->where('id', $id)->value('invocation_id'))->toBe('late-usage')
        ->and($budget->decide('event_media_extraction', 'openai', 'test', 0.75)->decision)->toBe('allow');
});

it('retains provider evidence for unknown costs until matching reconciliation', function (): void {
    $budget = app(AiBudget::class);
    $context = app(App\Features\Ai\Services\AiBudgetReservationContext::class);
    $reservations = app(App\Features\Ai\Actions\ManageAiBudgetReservationAction::class);
    $actor = App\Models\User::factory()->create();
    $id = (string) $budget->execute('event_media_extraction', 'openai', 'test', 0.75, fn () => $context->current());

    $reservations->recordInvocation($id, 'unknown-cost', 'resp_unknown', static fn (): ?float => null);

    expect(DB::table('ai_budget_reservations')->where('id', $id)->value('provider_request_id'))->toBe('resp_unknown')
        ->and(fn () => $reservations->reconcile($id, 'openai', 'resp_wrong', 0.25, (string) $actor->getKey()))->toThrow(InvalidArgumentException::class);

    $reservations->reconcile($id, 'openai', 'resp_unknown', 0.25, (string) $actor->getKey());

    expect(DB::table('ai_budget_reservations')->where('id', $id)->value('settled_at'))->not->toBeNull();
});

it('rejects paid calls inside an existing transaction before invoking the provider', function (): void {
    DB::beginTransaction();

    try {
        expect(fn () => app(AiBudget::class)->execute(
            'event_media_extraction',
            'openai',
            'test',
            0.75,
            static fn (): never => throw new LogicException('Provider must not be called.'),
        ))->toThrow(RuntimeException::class, 'AI budget reservations require an independent committed transaction.')
            ->and(DB::table('ai_budget_reservations')->count())->toBe(0);
    } finally {
        DB::rollBack();
    }
});

it('serializes independent PostgreSQL budget reservations and duplicate settlements', function (): void {
    $database = RealDriverFixture::createWorkerDatabase('ai_budget');
    $connection = 'ai_budget_race_parent';
    $previous = RealDriverFixture::useWorkerDatabase($database, $connection);

    try {
        expect(Artisan::call('migrate', [
            '--database' => $connection,
            '--path' => ['app/Features/Ai/Database/Migrations/2026_02_12_060000_create_ai_usage_logs_table.php'],
            '--force' => true,
        ]))->toBe(0);

        $results = runAiBudgetRace($database, 'reserve');
        $winners = array_values(array_filter($results, static fn (array $result): bool => $result['allowed'] === true));

        expect($winners)->toHaveCount(1)
            ->and(DB::table('ai_budget_reservations')->count())->toBe(1)
            ->and(DB::table('ai_budget_reservations')->whereNull('settled_at')->count())->toBe(1);

        $reservation = (string) $winners[0]['reservation'];

        expect(runAiBudgetRace($database, 'settle', $reservation))->toBe([['settled' => true], ['settled' => true]])
            ->and(AiUsageLog::query()->count())->toBe(1)
            ->and(DB::table('ai_budget_reservations')->whereNotNull('settled_at')->count())->toBe(1)
            ->and(DB::table('ai_budget_reservations')->where('id', $reservation)->value('provider_request_id'))->toBe('resp_race')
            ->and(app(App\Features\Ai\Services\AiUsageLedger::class)->currentPeriodCostUsd())->toBe(0.25);
    } finally {
        RealDriverFixture::restoreDatabase($previous, $connection);
        RealDriverFixture::dropDatabase($database);
    }
})->group('real-driver');

/**
 * @return list<array<string, mixed>>
 */
function runAiBudgetRace(string $database, string $mode, string $reservation = ''): array
{
    $directory = sys_get_temp_dir().'/ai-budget-race-'.Str::uuid();
    File::ensureDirectoryExists($directory);
    $processes = [];

    try {
        foreach ([0, 1] as $slot) {
            $process = new Process([
                PHP_BINARY,
                base_path('tests/Support/AiBudgetRaceWorker.php'),
                '--database='.$database,
                '--directory='.$directory,
                '--slot='.$slot,
                '--mode='.$mode,
                '--reservation='.$reservation,
            ], env: ['APP_ENV' => 'testing'], timeout: 90);
            $processes[] = $process;
            $process->start();
        }

        $results = [];

        foreach ($processes as $process) {
            $process->wait();
            expect($process->getExitCode())->toBe(0, $process->getOutput().' '.$process->getErrorOutput());
            $result = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            expect($result)->toBeArray();
            $results[] = $result;
        }

        return $results;
    } finally {
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }

        File::deleteDirectory($directory);
    }
}

it('retains the invocation identity before a paid request and settles late usage without request context', function (): void {
    config()->set('ai.budget.monthly_limit_usd', 1.0);
    $budget = app(AiBudget::class);
    $context = app(App\Features\Ai\Services\AiBudgetReservationContext::class);
    $reservations = app(App\Features\Ai\Actions\ManageAiBudgetReservationAction::class);

    $id = $budget->execute('event_media_extraction', 'openai', 'test', 0.75, function () use ($context, $reservations): string {
        $id = (string) $context->current();
        $reservations->attachInvocation($id, 'late-invocation');

        expect(fn () => $reservations->attachInvocation($id, 'duplicate-invocation'))->toThrow(LogicException::class);

        return $id;
    });

    expect($context->current())->toBeNull()
        ->and(DB::table('ai_budget_reservations')->where('id', $id)->value('invocation_id'))->toBe('late-invocation');

    $reservations->recordInvocation(null, 'late-invocation', 'resp_recovered', static function (): float {
        AiUsageLog::query()->create([
            'invocation_id' => 'late-invocation',
            'operation' => 'agent_prompt',
            'provider' => 'openai',
            'cost_usd' => 0.25,
            'currency' => 'USD',
        ]);

        return 0.25;
    });

    expect(DB::table('ai_budget_reservations')->where('id', $id)->value('provider_request_id'))->toBe('resp_recovered')
        ->and(DB::table('ai_budget_reservations')->where('id', $id)->value('settled_at'))->not->toBeNull()
        ->and($budget->decide('event_media_extraction', 'openai', 'test', 0.75)->decision)->toBe('allow');
});

it('retains the larger observed charge when conflicting evidence prevents settlement', function (): void {
    config()->set('ai.budget.monthly_limit_usd', 1.0);
    $budget = app(AiBudget::class);
    $context = app(App\Features\Ai\Services\AiBudgetReservationContext::class);
    $reservations = app(App\Features\Ai\Actions\ManageAiBudgetReservationAction::class);

    $id = $budget->execute('event_media_extraction', 'openai', 'test', 0.25, function () use ($context, $reservations): string {
        $id = (string) $context->current();
        $reservations->attachInvocation($id, 'conflicting-usage');
        $reservations->recordProviderReceipt('conflicting-usage', 'resp_expected');

        return $id;
    });

    $reservations->recordInvocation(null, 'conflicting-usage', 'resp_conflict', static function (): float {
        AiUsageLog::query()->create([
            'invocation_id' => 'conflicting-usage',
            'operation' => 'agent_prompt',
            'provider' => 'openai',
            'model' => 'test',
            'currency' => 'USD',
            'cost_usd' => 0.8,
        ]);

        return 0.8;
    });

    expect(DB::table('ai_budget_reservations')->where('id', $id)->value('settled_at'))->toBeNull()
        ->and(DB::table('ai_budget_reservations')->where('id', $id)->value('provider_request_id'))->toBe('resp_expected')
        ->and($budget->decide('event_media_extraction', 'openai', 'test', 0.2)->decision)->toBe('allow')
        ->and($budget->decide('event_media_extraction', 'openai', 'test', 0.21)->decision)->toBe('deny');
});

it('permits a reservation at the exact decimal budget boundary', function (): void {
    config()->set('ai.budget.monthly_limit_usd', 0.3);
    AiUsageLog::query()->create([
        'invocation_id' => 'decimal-budget-boundary',
        'operation' => 'agent_prompt',
        'provider' => 'openai',
        'model' => 'test',
        'currency' => 'USD',
        'cost_usd' => 0.1,
    ]);

    expect(app(AiBudget::class)->decide('event_media_extraction', 'openai', 'test', 0.2)->decision)->toBe('allow')
        ->and(app(AiBudget::class)->decide('event_media_extraction', 'openai', 'test', 0.20000001)->decision)->toBe('deny');
});

it('reads the complete budget ledger in a single database statement', function (): void {
    $budget = app(AiBudget::class);
    $budget->execute('event_media_extraction', 'openai', 'test', 0.75, static fn () => null);

    AiUsageLog::query()->create([
        'invocation_id' => 'independent-ledger-usage',
        'operation' => 'agent_prompt',
        'provider' => 'openai',
        'model' => 'test',
        'currency' => 'USD',
        'cost_usd' => 0.25,
    ]);

    $connection = DB::connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        expect(app(App\Features\Ai\Services\AiUsageLedger::class)->currentPeriodCostUsd())->toBe(1.0)
            ->and($connection->getQueryLog())->toHaveCount(1);
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }
});

it('reserves exact decimal estimates without floating point overcharging', function (): void {
    config()->set('ai.budget.monthly_limit_usd', 0.07);
    config()->set('ai.budget.privileged_approval_threshold_usd', 0.07);

    $budget = app(AiBudget::class);

    expect($budget->decide('agent_prompt', 'openai', 'test', 0.07)->decision)->toBe('allow')
        ->and($budget->decide('agent_prompt', 'openai', 'test', 0.070000001)->reasonCode)->toBe('monthly_budget_exceeded');

    $budget->execute('agent_prompt', 'openai', 'test', 0.07, static fn () => null);

    expect((float) DB::table('ai_budget_reservations')->value('estimated_cost_usd'))->toBe(0.07);
});

it('rejects estimates that round beyond the maximum stored decimal', function (): void {
    config()->set('ai.budget.monthly_limit_usd', 2_000_000);
    config()->set('ai.budget.privileged_approval_threshold_usd', 2_000_000);

    $budget = app(AiBudget::class);

    expect($budget->decide('agent_prompt', 'openai', 'test', 999999.999999999)->reasonCode)->toBe('cost_estimate_unavailable')
        ->and(fn () => $budget->execute('agent_prompt', 'openai', 'test', 999999.999999999, static fn (): never => throw new LogicException('Provider must not be called.')))
        ->toThrow(RuntimeException::class, 'cost_estimate_unavailable')
        ->and(DB::table('ai_budget_reservations')->count())->toBe(0);
});

it('preserves monthly AI spending when account attribution is detached and restored', function (): void {
    config()->set('ai.budget.monthly_limit_usd', 10.0);
    $account = User::factory()->create();
    $other = User::factory()->create();
    $log = AiUsageLog::query()->create([
        'invocation_id' => 'detached-budget-usage',
        'operation' => 'agent_prompt',
        'cost_usd' => 9.5,
        'currency' => 'USD',
        'user_id' => $account->getKey(),
    ]);
    $foreignLog = AiUsageLog::query()->create([
        'invocation_id' => 'foreign-budget-usage',
        'operation' => 'agent_prompt',
        'cost_usd' => 100,
        'currency' => 'MYR',
        'user_id' => $other->getKey(),
    ]);
    $contributor = app(AiAccountLifecycleContributor::class);
    $accountId = (string) $account->getKey();
    $budget = app(AiBudget::class);
    $snapshot = $contributor->snapshot($accountId);

    expect($snapshot)->toBe(['ai_usage_log_ids' => [$log->getKey()]])
        ->and($budget->decide('agent_prompt', 'openai', 'test', 0.5)->decision)->toBe('allow');

    $contributor->detach($accountId);

    expect($log->refresh()->user_id)->toBeNull()
        ->and($budget->decide('agent_prompt', 'openai', 'test', 1.0)->decision)->toBe('deny');

    app(ManageAiUsageAccountLifecycleAction::class)->restore($accountId, [
        'ai_usage_log_ids' => [$log->getKey(), $foreignLog->getKey(), 'invalid'],
    ]);
    $contributor->restore($accountId, $snapshot);

    expect($log->refresh()->user_id)->toBe($account->getKey())
        ->and($foreignLog->refresh()->user_id)->toBe($other->getKey())
        ->and(AiUsageLog::query()->count())->toBe(2)
        ->and($budget->decide('agent_prompt', 'openai', 'test', 1.0)->decision)->toBe('deny');
});
