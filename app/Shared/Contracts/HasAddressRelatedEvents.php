<?php

declare(strict_types=1);

namespace App\Shared\Contracts;

use Illuminate\Database\Eloquent\Relations\Relation;

interface HasAddressRelatedEvents
{
    public function events(): Relation;
}
