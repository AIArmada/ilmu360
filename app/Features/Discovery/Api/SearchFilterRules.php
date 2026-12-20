<?php

declare(strict_types=1);

namespace App\Features\Discovery\Api;

interface SearchFilterRules
{
    /**
     * @return array<string, mixed>
     */
    public function rules(mixed $filters): array;
}
