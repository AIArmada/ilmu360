<?php

declare(strict_types=1);

namespace App\Features\Ai\Actions;

use App\Features\Ai\Models\AiModelPricing;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

class CreateAiModelPricingAction
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function handle(array $attributes): AiModelPricing
    {
        $pricing = AiModelPricing::query()->create($attributes);

        if (! $pricing->exists) {
            throw new RuntimeException('AI model pricing was not created.');
        }

        return $pricing;
    }
}
