<?php

declare(strict_types=1);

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

if (getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('APP_ENV') !== 'testing'
    || getenv('DB_DATABASE') !== 'ilmu360_discovery_benchmark'
    || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('APP_URL') !== 'http://127.0.0.1:8099'
    || count($argv) !== 2
    || ! chdir($argv[1])) {
    throw new RuntimeException('Disposable discovery benchmark runner required.');
}

$_ENV['APP_RUNNING_IN_CONSOLE'] = false;
ini_set('zend.exception_ignore_args', '1');

require getcwd().'/vendor/autoload.php';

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

try {
    $worker->boot();
    $booted = true;
    $app = $worker->application();
    $app->make('events')->listen(WorkerErrorOccurred::class, static function (WorkerErrorOccurred $event) use ($recordException, &$failed): void {
        $failed = true;
        $recordException($event->exception);
    });
    $worker->onRequestHandled(static function (Request $request, Response $response, Application $sandbox): void {
        if (! $sandbox->bound('config') || $sandbox->make('db')->connection()->selectOne('select 1 as probe') === null) {
            throw new RuntimeException('Octane sandbox configuration or database connection unavailable.');
        }
    });
    $handler = $app->make(ExceptionHandler::class);

    if ($handler instanceof Handler) {
        $handler->reportable($recordException);
    }

    foreach (['/up', '/up', '/majlis', '/institusi', '/penceramah', '/rujukan', '/tempat'] as $path) {
        $client->status = null;

        try {
            $worker->handle(Request::create('http://127.0.0.1:8099'.$path), new RequestContext);
            $worker->operationReleased();
            printf("%s status=%s root_config=%s\n", $path, (string) $client->status, $app->bound('config') ? 'bound' : 'missing');
        } catch (Throwable $exception) {
            $recordException($exception);
            $failed = true;

            break;
        }

        if ($failed || $client->status !== 200 || ! $app->bound('config')) {
            $failed = true;

            break;
        }
    }
} catch (Throwable $exception) {
    $recordException($exception);
    $failed = true;
} finally {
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
