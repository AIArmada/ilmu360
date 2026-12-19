<?php

declare(strict_types=1);

namespace Tests\Support;

final class DeniedAdminPersonReadPolicy
{
    public function viewAny(): bool
    {
        return true;
    }

    public function view(): bool
    {
        return false;
    }

    public function update(): bool
    {
        return true;
    }
}
