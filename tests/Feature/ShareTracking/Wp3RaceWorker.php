<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\ShareTracking\Api\GuestShareClaims;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Models\User;
use App\Shared\ShareTracking\ShareRequestContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\RealDriverFixture;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

$options = getopt('', [
    'database:',
    'app-url:',
    'mode:',
    'ready-dir:',
    'slot:',
]);

$fail = static function (string $message, int $exit = 1): never {
    echo json_encode(['ok' => false, 'error' => $message], JSON_THROW_ON_ERROR)."\n";

    exit($exit);
};

$database = (string) ($options['database'] ?? '');
$mode = (string) ($options['mode'] ?? '');
$readyDir = (string) ($options['ready-dir'] ?? '');
$slot = (int) ($options['slot'] ?? 0);

if (preg_match('/^share_rewards_test_[a-z0-9_]{1,43}$/', $database) !== 1) {
    $fail('Refusing a database outside the isolated worker namespace.');
}

if (! str_starts_with($database, 'share_rewards_test_wp3_')) {
    $fail('Refusing a database outside the WP3 worker namespace.');
}

if (! in_array($mode, ['claim', 'claim_solo', 'slug', 'slug_solo', 'guest_slug_solo', 'delete_solo'], true) || $readyDir === '' || ! in_array($slot, [0, 1], true)) {
    $fail('Missing race job arguments.');
}

$payloadFile = $readyDir.'/payload.json';

if (! is_file($payloadFile)) {
    $fail('Missing race payload.');
}

$payload = json_decode((string) file_get_contents($payloadFile), true);

if (! is_array($payload)) {
    $fail('Race payload must be JSON.');
}

$basePath = realpath(__DIR__.'/../../../');

if (! is_string($basePath) || ! is_file($basePath.'/bootstrap/app.php')) {
    $fail('Unable to locate the application base path.');
}

require $basePath.'/vendor/autoload.php';

$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$workerConfig = RealDriverFixture::connectionConfig($database);

config(['database.connections.wp3_race_worker' => $workerConfig]);
config(['database.default' => 'wp3_race_worker']);
config(['app.url' => (string) ($options['app-url'] ?? config('app.url'))]);
config([
    'cache.default' => 'array',
    'queue.default' => 'sync',
    'session.driver' => 'array',
    'mail.default' => 'array',
]);
DB::purge('wp3_race_worker');

OwnerContext::setForRequest(null);

try {
    DB::connection()->getPdo();

    DB::connection()->statement("SET TIME ZONE 'UTC'");
} catch (Throwable $exception) {
    $fail('Worker database fixture is not reachable: '.$exception->getMessage());
}

$solo = ($payload['solo'] ?? false) === true;

if (! $solo) {
    $peer = $slot === 0 ? 1 : 0;

    file_put_contents($readyDir.'/ready-'.$slot, (string) getmypid());

    $deadline = microtime(true) + 60;

    while (! is_file($readyDir.'/ready-'.$peer)) {
        if (microtime(true) > $deadline) {
            $fail('Race peer never arrived at the start barrier.');
        }

        usleep(5000);
    }
}

try {
    $report = match ($mode) {
        'claim' => (static function () use ($slot, $payload): array {
            $userIds = is_array($payload['user_ids'] ?? null) ? $payload['user_ids'] : [];
            $claimant = User::query()->whereKey((string) ($userIds[$slot] ?? ''))->firstOrFail();

            $result = app(GuestShareClaims::class)->claim((string) $claimant->getKey(), $claimant->getMorphClass(), (string) ($payload['capability'] ?? ''),
                true
            );

            return ['result' => $result->value];
        })(),
        'claim_solo' => (static function () use ($payload, $readyDir): array {
            $claimant = User::query()->whereKey((string) ($payload['user_id'] ?? ''))->firstOrFail();

            file_put_contents($readyDir.'/attempting-0', (string) microtime(true));

            $attemptedAt = microtime(true);

            $result = app(GuestShareClaims::class)->claim((string) $claimant->getKey(), $claimant->getMorphClass(), (string) ($payload['capability'] ?? ''),
                true
            );

            $returnedAt = microtime(true);

            return [
                'result' => $result->value,
                'attempted_at' => $attemptedAt,
                'returned_at' => $returnedAt,
            ];
        })(),
        'slug' => (static function () use ($payload): array {
            $sharer = User::query()->whereKey((string) ($payload['user_id'] ?? ''))->firstOrFail();

            $link = app(AffiliatesShareTrackingService::class)->createOrReuseLink(
                $sharer,
                (string) ($payload['url'] ?? ''),
                'Majlis',
                'web'
            );

            $token = AffiliateLink::query()->whereKey($link->id)->value('custom_slug');

            return [
                'link_id' => $link->id,
                'token' => (string) $token,
            ];
        })(),
        'slug_solo' => (static function () use ($payload, $readyDir): array {
            $sharer = User::query()->whereKey((string) ($payload['user_id'] ?? ''))->firstOrFail();

            file_put_contents($readyDir.'/attempting-0', (string) microtime(true));

            $attemptedAt = microtime(true);

            $link = app(AffiliatesShareTrackingService::class)->createOrReuseLink(
                $sharer,
                (string) ($payload['url'] ?? ''),
                'Majlis',
                'web'
            );

            $returnedAt = microtime(true);
            $row = AffiliateLink::query()->whereKey($link->id)->firstOrFail();

            return [
                'link_id' => $link->id,
                'token' => (string) $row->custom_slug,
                'url' => app(AffiliatesShareTrackingService::class)->shortUrlForLink($row),
                'attempted_at' => $attemptedAt,
                'returned_at' => $returnedAt,
            ];
        })(),
        'guest_slug_solo' => (static function () use ($payload, $readyDir): array {
            $request = Request::create((string) ($payload['url'] ?? ''), 'GET');
            $request->headers->set('X-Guest-Credential', (string) ($payload['credential'] ?? ''));

            file_put_contents($readyDir.'/attempting-0', (string) microtime(true));

            $attemptedAt = microtime(true);

            $result = app(AffiliatesShareTrackingService::class)->sharePayload(
                null,
                (string) ($payload['url'] ?? ''),
                'Majlis',
                'Majlis',
                'web',
                ShareRequestContext::fromRequest($request));

            $returnedAt = microtime(true);

            return [
                'link_id' => (string) AffiliateLink::query()->where('custom_slug', (string) $result['tracking_token'])->value('id'),
                'token' => (string) $result['tracking_token'],
                'url' => (string) $result['url'],
                'reissued_credential' => $result['guest_credential'] ?? null,
                'reissued_capability' => $result['guest_claim_capability'] ?? null,
                'attempted_at' => $attemptedAt,
                'returned_at' => $returnedAt,
            ];
        })(),
        'delete_solo' => (static function () use ($payload, $readyDir): array {
            $victim = User::query()->whereKey((string) ($payload['user_id'] ?? ''))->firstOrFail();

            file_put_contents($readyDir.'/attempting-0', (string) microtime(true));

            $attemptedAt = microtime(true);

            $victim->delete();

            $returnedAt = microtime(true);

            return [
                'deleted' => true,
                'attempted_at' => $attemptedAt,
                'returned_at' => $returnedAt,
            ];
        })(),
    };
} catch (Throwable $exception) {
    $fail($exception::class.': '.$exception->getMessage());
}

echo json_encode(['ok' => true, 'slot' => $slot] + $report, JSON_THROW_ON_ERROR)."\n";

exit(0);
