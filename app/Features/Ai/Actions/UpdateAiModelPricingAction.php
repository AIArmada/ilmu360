<?php

declare(strict_types=1);

namespace App\Features\Ai\Actions;

use App\Features\Ai\Models\AiModelPricing;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

class UpdateAiModelPricingAction
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function handle(AiModelPricing $pricing, array $attributes): AiModelPricing
    {
        return DB::transaction(function () use ($pricing, $attributes): AiModelPricing {
            $current = AiModelPricing::query()->whereKey($pricing->getKey())->lockForUpdate()->firstOrFail();
            $current->fill($attributes);

            if (! $current->save()) {
                throw new RuntimeException('AI model pricing was not updated.');
            }

            return $current;
        });
    }
}
