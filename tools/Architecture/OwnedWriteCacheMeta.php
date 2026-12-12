<?php

declare(strict_types=1);

namespace Tools\Architecture;

use App\Platform\FeatureCatalog;
use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;
use RuntimeException;

final readonly class OwnedWriteCacheMeta implements ResultCacheMetaExtension
{
    public function __construct(private string $projectRoot) {}

    public function getKey(): string
    {
        return 'ilmu360.owned-write';
    }

    public function getHash(): string
    {
        $state = [FeatureCatalog::scan($this->projectRoot), gmdate('Y-m-d')];
        $files = [$this->projectRoot.'/tools/architecture.json', __DIR__.'/../../app/Platform/FeatureCatalog.php'];

        foreach ([$this->projectRoot.'/config/*.php', __DIR__.'/*.php'] as $pattern) {
            $matches = glob($pattern);

            if ($matches === false) {
                throw new RuntimeException("Cannot enumerate policy inputs: {$pattern}");
            }

            array_push($files, ...$matches);
        }

        sort($files, SORT_STRING);

        foreach ($files as $file) {
            $hash = hash_file('sha256', $file);

            if ($hash === false) {
                throw new RuntimeException("Cannot hash policy input: {$file}");
            }

            $state[$file] = $hash;
        }

        return hash('sha256', serialize($state));
    }
}
