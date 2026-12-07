<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class RateLimitServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    #[\Override]
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap services.
     * Configures rate limits per documentation B9e.
     */
    public function boot(): void
    {
        RateLimiter::for('mcp-admin', fn (Request $request): array => $this->mcpLimits($request, 'admin'));
        RateLimiter::for('mcp-member', fn (Request $request): array => $this->mcpLimits($request, 'member'));

        // Public search: 30 per minute per IP
        RateLimiter::for('search', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));

        RateLimiter::for('discovery-catalog', function (Request $request): Limit {
            $actor = $request->user('sanctum');
            $identity = $actor !== null ? 'account:'.$actor->getAuthIdentifier() : 'ip:'.$request->ip();

            return Limit::perMinute(120)->by($identity);
        });

        RateLimiter::for('event-submission', function (Request $request): Limit {
            $authenticated = $request->user() !== null || $request->user('sanctum') !== null;

            $audience = $authenticated ? 'authenticated' : 'guest';

            return Limit::perHour($authenticated ? 20 : 5)->by($audience.':'.$request->ip());
        });

        RateLimiter::for('event-media-extraction', fn (Request $request): Limit => Limit::perHour(5)->by($request->ip()));

        // Registration: 10 per hour per IP
        RateLimiter::for('registration', fn (Request $request) => Limit::perHour(10)->by($request->ip()));

        // Report submission: 3 per hour per user/IP
        RateLimiter::for('reports', fn (Request $request) => Limit::perHour(3)->by($request->user()?->id ?: $request->ip()));

        // Share tracking payloads can create guest-scoped affiliate records.
        RateLimiter::for('share-tracking', fn (Request $request) => Limit::perMinute(60)->by($request->user()?->id ?: $request->ip()));

        // Guest-share claims prove ownership with a bearer capability: tight
        // ceiling keyed by both account and network address.
        RateLimiter::for('share-claim', fn (Request $request) => Limit::perMinute(10)->by(($request->user()?->id ?: 'guest').'|'.$request->ip()));

        // Native mobile telemetry is batched and may be sent frequently by iOS/Android clients.
        RateLimiter::for('mobile-telemetry', function (Request $request) {
            $actor = $request->user('sanctum');
            $identifier = $actor !== null
                ? 'account:'.$actor->getAuthIdentifier()
                : 'ip:'.$request->ip();

            return Limit::perMinute(120)->by($identifier);
        });
    }

    /** @return list<Limit> */
    private function mcpLimits(Request $request, string $audience): array
    {
        $identity = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());
        $key = $audience.':'.$identity;
        $limits = [
            Limit::perMinute(max(1, (int) config("mcp.rate_limits.{$audience}.requests", 120)))->by($key.':requests'),
        ];
        $payload = $request->json()->all();
        $calls = array_is_list($payload) ? $payload : [$payload];
        $groups = [];

        foreach ($calls as $call) {
            if (! is_array($call)) {
                continue;
            }

            $params = $call['params'] ?? null;
            $name = is_array($params) && is_string($params['name'] ?? null) ? $params['name'] : '';
            $method = $call['method'] ?? null;

            if ($method === 'prompts/get' && str_ends_with($name, '-image-prompt')) {
                $groups['expensive'] = true;

                continue;
            }

            if ($method !== 'tools/call') {
                continue;
            }
            $operation = preg_replace('/^(admin|member)-/', '', $name) ?? '';
            $group = match (true) {
                str_starts_with($operation, 'batch-'),
                str_starts_with($operation, 'upload-'),
                str_contains($operation, 'extract'),
                $operation === 'read-debug-log' => 'expensive',
                in_array($operation, ['search', 'fetch'], true),
                str_starts_with($operation, 'get-'),
                str_starts_with($operation, 'list-'),
                str_starts_with($operation, 'find-'),
                str_starts_with($operation, 'search-'),
                str_starts_with($operation, 'preview-'),
                str_starts_with($operation, 'validate-') => 'read',
                default => 'write',
            };

            if ($group !== 'read') {
                $groups[$group] = true;
            }
        }

        foreach (array_keys($groups) as $group) {
            $default = $group === 'expensive' ? 10 : 30;
            $limits[] = Limit::perMinute(max(1, (int) config("mcp.rate_limits.{$audience}.{$group}", $default)))->by($key.':'.$group);
        }

        return $limits;
    }
}
