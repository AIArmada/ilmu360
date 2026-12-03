<?php

declare(strict_types=1);

namespace App\Features\Ai\Actions;

use App\Features\Ai\Models\AiModelPricing;
use Lorisleiva\Actions\Concerns\AsAction;

class DeleteAiModelPricingsAction
{
    use AsAction;

    public function __construct(private DeleteAiModelPricingAction $deleteAiModelPricing) {}

    /**
     * @param  list<string>  $pricingIds
     */
    public function handle(array $pricingIds): void
    {
        foreach (array_chunk(array_unique($pricingIds), 500) as $ids) {
            AiModelPricing::query()
                ->whereKey($ids)
                ->get()
                ->each(function (AiModelPricing $pricing): void {
                    $this->deleteAiModelPricing->handle($pricing);
                });
        }
    }
}
