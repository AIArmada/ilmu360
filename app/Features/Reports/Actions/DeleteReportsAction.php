<?php

declare(strict_types=1);

namespace App\Features\Reports\Actions;

use App\Features\Reports\Contracts\ReportLifecycle;
use App\Features\Reports\Models\Report;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class DeleteReportsAction
{
    use AsAction;

    public function __construct(
        private ReportLifecycle $lifecycle,
    ) {}

    /**
     * @param  array<int, int|string>  $reportIds
     */
    public function handle(array $reportIds): void
    {
        $ids = array_values(array_unique(array_filter($reportIds, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));

        foreach (array_chunk($ids, 100) as $batch) {
            $reports = Report::query()->whereKey($batch)->get()->keyBy('id');

            foreach ($batch as $id) {
                $report = $reports->get($id);

                if ($report instanceof Report) {
                    $this->lifecycle->delete($report);
                }
            }
        }
    }
}
