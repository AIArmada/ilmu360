<?php

declare(strict_types=1);

namespace App\Shared\Contracts;

interface PublicSearchIndexable
{
    public function shouldBeSearchable(): bool;

    /** @return void */
    public function searchableSync();

    /** @return void */
    public function unsearchableSync();

    /** @return string */
    public function getScoutKeyName();
}
