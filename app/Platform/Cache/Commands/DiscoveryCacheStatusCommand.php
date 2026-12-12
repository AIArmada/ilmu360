<?php

declare(strict_types=1);

namespace App\Platform\Cache\Commands;

use App\Shared\Cache\DiscoveryCache;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Inspect discovery cache configuration and active version keys')]
#[Signature('discovery:cache-status')]
final class DiscoveryCacheStatusCommand extends Command
{
    public function handle(DiscoveryCache $cache): int
    {
        $enabled = (bool) config('discovery.cache.enabled', true);
        $configuredStore = config('discovery.cache.store');
        $activeStore = is_string($configuredStore) && $configuredStore !== ''
            ? $configuredStore
            : (string) config('cache.default');
        $configuredDriver = config('discovery.search.driver');
        $activeDriver = is_string($configuredDriver) && $configuredDriver !== ''
            ? $configuredDriver
            : (string) config('scout.driver');

        $this->components->twoColumnDetail('Cache Enabled', $enabled ? 'true' : 'false');
        $this->components->twoColumnDetail('Cache Store', $activeStore);
        $this->components->twoColumnDetail('Search Driver', $activeDriver);

        $this->components->twoColumnDetail('Generation Store', (string) config('discovery.cache.generation_store', 'database'));

        $configuredVersions = config('discovery.cache.versions', []);
        $versions = is_array($configuredVersions) ? $configuredVersions : [];
        $rows = [];

        foreach ($versions as $name => $versionKey) {
            if (! is_string($versionKey) || $versionKey === '') {
                continue;
            }

            $current = $cache->existingVersion($versionKey);
            $rows[] = [
                'name' => (string) $name,
                'key' => $versionKey,
                'version' => $current ?? '<cold>',
            ];
        }

        $this->table(['Scope', 'Version Key', 'Current Version'], $rows);

        return self::SUCCESS;
    }
}
