<?php

declare(strict_types=1);

namespace App\Features\Ai\Actions;

use App\Features\Ai\Models\AiModelPricing;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

class DeleteAiModelPricingAction
{
    use AsAction;

    public function handle(AiModelPricing $pricing): void
    {
        if (! $pricing->delete()) {
            throw new RuntimeException('AI model pricing was not deleted.');
        }
    }
}
