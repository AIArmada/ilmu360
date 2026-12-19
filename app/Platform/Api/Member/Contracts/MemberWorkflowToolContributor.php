<?php

declare(strict_types=1);

namespace App\Platform\Api\Member\Contracts;

interface MemberWorkflowToolContributor
{
    public function priority(): int;

    /**
     * @return array<string, array<string, mixed>>
     */
    public function tools(): array;
}
