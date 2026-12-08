<?php

declare(strict_types=1);

use AIArmada\FilamentCommerceSupport\Actions\SaveNavigationSettings;
use AIArmada\FilamentCommerceSupport\Settings\CommerceNavigationSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Contracts\Client;
use Laravel\Octane\Events\WorkerErrorOccurred;
use Laravel\Octane\OctaneResponse;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Worker;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;

if (getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('APP_ENV') !== 'testing'
    || getenv('DB_DATABASE') !== 'ilmu360_discovery_benchmark'
    || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('APP_URL') !== 'http://127.0.0.1:8099'
    || ! in_array(count($argv), [2, 3], true)
    || (isset($argv[2]) && ! in_array($argv[2], ['read-navigation', 'write-navigation'], true))
    || ! chdir($argv[1])) {
    throw new RuntimeException('Disposable discovery benchmark runner required.');
}

ini_set('zend.exception_ignore_args', '1');

require getcwd().'/vendor/autoload.php';

if (isset($argv[2])) {
    $application = require getcwd().'/bootstrap/app.php';
    $application->make(ConsoleKernel::class)->bootstrap();
    $settings = $application->make(CommerceNavigationSettings::class);

    if ($argv[2] === 'read-navigation') {
        echo json_encode(['groups' => $settings->groups, 'overrides' => $settings->overrides], JSON_THROW_ON_ERROR);

        exit(0);
    }

    $payload = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($payload) || ! is_array($payload['groups'] ?? null) || ! is_array($payload['overrides'] ?? null)) {
        throw new RuntimeException('Invalid disposable navigation fixture.');
    }

    $application->make(SaveNavigationSettings::class)->execute($settings, $payload['groups'], $payload['overrides']);

    exit(0);
}

$_ENV['APP_RUNNING_IN_CONSOLE'] = false;

$navigationProcess = static function (string $operation, ?array $payload = null): string {
    $process = new Process([PHP_BINARY, __FILE__, getcwd(), $operation], timeout: 60);

    if ($payload !== null) {
        $process->setInput(json_encode($payload, JSON_THROW_ON_ERROR));
    }

    $process->mustRun();

    return $process->getOutput();
};

$recordException = static function (Throwable $exception): void {
    do {
        fwrite(STDERR, sprintf("%s: %s at %s:%d\n%s\n",
            $exception::class, $exception->getMessage(), $exception->getFile(), $exception->getLine(), $exception->getTraceAsString()));
        $exception = $exception->getPrevious();
    } while ($exception instanceof Throwable);
};

$client = new class($recordException) implements Client
{
    public ?int $status = null;

    public function __construct(private readonly Closure $recordException) {}

    public function marshalRequest(RequestContext $context): array
    {
        return [Request::create('http://127.0.0.1:8099/up'), $context];
    }

    public function respond(RequestContext $context, OctaneResponse $response): void
    {
        $this->status = $response->response->getStatusCode();
    }

    public function error(Throwable $e, Application $app, Request $request, RequestContext $context): void
    {
        ($this->recordException)($e);
        $this->status = 500;
    }
};

$factory = new ApplicationFactory(getcwd());
$worker = new Worker($factory, $client);
$booted = false;
$failed = false;
$originalNavigation = null;
$navigationMutated = false;
$probeKey = 'OctaneWorkerNavigationProbe';
$expectedProbe = null;

try {
    $originalNavigation = json_decode($navigationProcess('read-navigation'), true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($originalNavigation) || ! is_array($originalNavigation['groups'] ?? null)
        || ! is_array($originalNavigation['overrides'] ?? null)
        || array_key_exists($probeKey, $originalNavigation['groups'])
        || array_key_exists($probeKey, $originalNavigation['overrides'])) {
        throw new RuntimeException('Unexpected initial navigation fixture.');
    }

    $worker->boot();
    $booted = true;
    $app = $worker->application();
    $app->make('events')->listen(WorkerErrorOccurred::class, static function (WorkerErrorOccurred $event) use ($recordException, &$failed): void {
        $failed = true;
        $recordException($event->exception);
    });
    $worker->onRequestHandled(static function (Request $request, Response $response, Application $sandbox) use ($probeKey, &$expectedProbe): void {
        if (! $sandbox->bound('config') || $sandbox->make('db')->connection()->selectOne('select 1 as probe') === null) {
            throw new RuntimeException('Octane sandbox configuration or database connection unavailable.');
        }

        $groups = $sandbox->make('config')->get('commerce-support.filament.navigation.groups', []);
        $items = $sandbox->make('config')->get('commerce-support.filament.navigation.items', []);

        if (! is_array($groups) || ! is_array($items)
            || ($expectedProbe === null && (array_key_exists($probeKey, $groups) || array_key_exists($probeKey, $items)))
            || ($expectedProbe !== null && (($groups[$probeKey]['label'] ?? null) !== $expectedProbe
                || ($items[$probeKey]['label'] ?? null) !== $expectedProbe))) {
            throw new RuntimeException('Octane navigation did not reflect the persisted fixture for this request.');
        }
    });
    $handler = $app->make(ExceptionHandler::class);

    if ($handler instanceof Handler) {
        $handler->reportable($recordException);
    }

    $runRequest = static function (string $path) use ($worker, $client, $app, $probeKey, &$failed): void {
        $client->status = null;
        $worker->handle(Request::create('http://127.0.0.1:8099'.$path), new RequestContext);
        $worker->operationReleased();
        printf("%s status=%s root_config=%s\n", $path, (string) $client->status, $app->bound('config') ? 'bound' : 'missing');

        if ($failed || $client->status !== 200 || ! $app->bound('config')) {
            throw new RuntimeException('Octane request lifecycle failed.');
        }

        $rootConfig = $app->make('config');

        if (array_key_exists($probeKey, $rootConfig->get('commerce-support.filament.navigation.groups', []))
            || array_key_exists($probeKey, $rootConfig->get('commerce-support.filament.navigation.items', []))) {
            throw new RuntimeException('Request navigation leaked into the root worker container.');
        }
    };

    foreach (['/up', '/up', '/majlis', '/institusi', '/penceramah', '/rujukan', '/tempat'] as $path) {
        $runRequest($path);
    }

    foreach (['First persisted navigation', 'Second persisted navigation'] as $label) {
        $payload = $originalNavigation;
        $payload['groups'][$probeKey] = ['label' => $label, 'sort' => 999];
        $payload['overrides'][$probeKey] = ['label' => $label, 'group' => $probeKey];
        $navigationMutated = true;
        $navigationProcess('write-navigation', $payload);
        $expectedProbe = $label;
        $runRequest('/up');
        $runRequest('/majlis');
        printf("Navigation mutation observed: %s\n", $label);
    }

    $navigationProcess('write-navigation', $originalNavigation);
    $navigationMutated = false;
    $expectedProbe = null;
    $runRequest('/up');
    $runRequest('/majlis');
    echo "Navigation restored without worker restart or root configuration leakage.\n";
} catch (Throwable $exception) {
    $recordException($exception);
    $failed = true;
} finally {
    if ($navigationMutated && $originalNavigation !== null) {
        try {
            $navigationProcess('write-navigation', $originalNavigation);
        } catch (Throwable $exception) {
            $recordException($exception);
            $failed = true;
        }
    }

    if ($booted) {
        try {
            $worker->terminate();
        } catch (Throwable $exception) {
            $recordException($exception);
            $failed = true;
        }
    }
}

exit((int) $failed);
