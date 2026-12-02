<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use Closure;

final class NavigationBadgeMemo
{
    /** @var array<string, int> */
    private array $counts = [];

    /** @param Closure(): int $resolve */
    public function remember(string $key, Closure $resolve): int
    {
        return $this->counts[$key] ??= $resolve();
    }

    public function forget(string $key): void
    {
        unset($this->counts[$key]);
    }
}
