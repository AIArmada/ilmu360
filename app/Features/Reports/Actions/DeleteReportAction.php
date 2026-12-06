<?php

declare(strict_types=1);

namespace App\Features\Reports\Actions;

use App\Features\Reports\Api\ReportCommands;
use App\Features\Reports\Models\Report;
use App\Shared\Auth\AccountActor;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class DeleteReportAction
{
    use AsAction;

    public function __construct(
        private ReportCommands $commands,
    ) {}

    public function handle(Report|string $report, AccountActor $actor): void
    {
        $this->commands->delete($report instanceof Report ? (string) $report->getKey() : $report, $actor);
    }
}
