<?php

declare(strict_types=1);

namespace App\Platform\Admin\Filament;

use Filament\Panel;

final class UrusPanel extends Panel
{
    #[\Override]
    public function bootTenancy(): void
    {
        if ($this->isTenancyBooted || ! $this->hasTenancy()) {
            return;
        }

        $this->isTenancyBooted = true;
    }
}
