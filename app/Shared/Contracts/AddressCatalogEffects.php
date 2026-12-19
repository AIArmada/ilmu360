<?php

declare(strict_types=1);

namespace App\Shared\Contracts;

interface AddressCatalogEffects
{
    public function invalidateLocationCatalogs(): void;
}
