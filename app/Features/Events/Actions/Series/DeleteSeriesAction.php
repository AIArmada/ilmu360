<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Series;

use AIArmada\Events\Features\Catalog\Actions\DeleteEventSeriesAction;
use App\Features\Events\Models\Series;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class DeleteSeriesAction
{
    use AsAction;

    public function __construct(private DeleteEventSeriesAction $series) {}

    public function handle(string $seriesId): bool
    {
        return $this->series->handle(new Series, $seriesId);
    }
}
