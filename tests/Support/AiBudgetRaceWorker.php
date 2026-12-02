<?php

declare(strict_types=1);

use App\Features\Ai\Actions\ManageAiBudgetReservationAction;
use App\Features\Ai\Api\AiBudget;
use App\Features\Ai\Models\AiUsageLog;
use App\Features\Ai\Services\AiBudgetReservationContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\RealDriverFixture;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

$options = getopt('', ['database:', 'directory:', 'slot:', 'mode:', 'reservation:']);
$database = (string) ($options['database'] ?? '');
$directory = (string) ($options['directory'] ?? '');
$slot = (string) ($options['slot'] ?? '');
$mode = (string) ($options['mode'] ?? '');
$reservation = (string) ($options['reservation'] ?? '');

if (preg_match('/^share_rewards_test_[a-z0-9_]{1,43}$/', $database) !== 1
    || ! is_dir($directory) || ! in_array($slot, ['0', '1'], true)
    || ! in_array($mode, ['reserve', 'settle'], true)) {
    exit(1);
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

RealDriverFixture::useWorkerDatabase($database, 'ai_budget_race_worker');
config([
    'ai.budget.monthly_limit_usd' => 1.0,
    'ai.usage_tracking.enabled' => true,
    'ai.usage_tracking.currency' => 'USD',
    'cache.default' => 'array',
    'queue.default' => 'sync',
    'session.driver' => 'array',
]);

DB::connection()->getPdo();
file_put_contents($directory.'/ready-'.$slot, 'ready');
$deadline = microtime(true) + 30;

while (! is_file($directory.'/ready-'.($slot === '0' ? '1' : '0'))) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('AI budget race peer did not arrive.');
    }

    usleep(5000);
}

if ($mode === 'reserve') {
    try {
        $result = app(AiBudget::class)->execute('event_media_extraction', 'openai', 'test', 0.75, static function (): array {
            if (DB::transactionLevel() !== 0) {
                throw new LogicException('Provider callback ran in a database transaction.');
            }

            return ['allowed' => true, 'reservation' => app(AiBudgetReservationContext::class)->current()];
        });
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() !== 'AI operation is unavailable: monthly_budget_exceeded.') {
            throw $exception;
        }

        $result = ['allowed' => false];
    }
} else {
    app(ManageAiBudgetReservationAction::class)->recordInvocation($reservation, 'race-usage', 'resp_race', static function (): float {
        AiUsageLog::query()->firstOrCreate(['invocation_id' => 'race-usage'], [
            'operation' => 'agent_prompt',
            'provider' => 'openai',
            'model' => 'test',
            'currency' => 'USD',
            'cost_usd' => 0.25,
        ]);

        return 0.25;
    });

    $result = ['settled' => true];
}

echo json_encode($result, JSON_THROW_ON_ERROR);
