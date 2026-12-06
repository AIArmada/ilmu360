<?php

declare(strict_types=1);

namespace App\Features\Reports\Actions;

use AIArmada\CommerceSupport\Features\Reporting\Actions\TransitionReport;
use AIArmada\CommerceSupport\Features\Reporting\Api\ReportStatus;
use App\Features\Reports\Api\ReportTriageContract;
use App\Features\Reports\Models\Report;
use App\Features\Reports\Notifications\ReportResolvedNotification;
use App\Models\User;
use App\Shared\Auth\AccountActor;
use App\Shared\Auth\AccountDirectory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;
use Throwable;

final readonly class TriageReportAction
{
    use AsAction;

    public function __construct(
        private AccountDirectory $accounts,
        private ReportTriageContract $triage,
        private TransitionReport $transitionReport,
    ) {}

    public function handle(string $reportId, string $action, ?string $resolutionNote, AccountActor $actor): Report
    {
        if (! $this->triage->canTriage($actor)) {
            throw new AuthorizationException;
        }

        $resolutionNote = is_string($resolutionNote) && trim($resolutionNote) !== ''
            ? trim($resolutionNote)
            : null;

        $report = DB::transaction(function () use ($action, $reportId, $resolutionNote, $actor): Report {
            $targetStatus = match ($action) {
                'triage' => ReportStatus::Triaged,
                'resolve' => ReportStatus::Resolved,
                'dismiss' => ReportStatus::Dismissed,
                'reopen' => ReportStatus::Open,
                default => throw new InvalidArgumentException('Unsupported report triage action.'),
            };

            $report = Report::query()->whereKey($reportId)->lockForUpdate()->firstOrFail();

            if (! array_key_exists($action, $this->triage->availableActions($report->status->value))) {
                throw ValidationException::withMessages([
                    'status' => __('This report is no longer in a status that allows this action. Please refresh.'),
                ]);
            }

            $reviewer = User::query()->findOrFail($actor->actorId());

            if (! $this->transitionReport->execute($reportId, $targetStatus, $reviewer, $resolutionNote)) {
                throw new RuntimeException('Report transition was rejected.');
            }

            return $report->fresh(['reportable', 'reporter', 'reviewedBy', 'media']) ?? $report;
        });

        $this->notifyReporter($report, $action);

        return $report;
    }

    private function notifyReporter(Report $report, string $action): void
    {
        if (! in_array($action, ['resolve', 'dismiss'], true)) {
            return;
        }

        try {
            $reporterId = $report->reporter_id;
            $reporter = $reporterId !== null ? $this->accounts->resolveNotifiable((string) $reporterId) : null;

            $reporter?->notify(new ReportResolvedNotification($report));
        } catch (Throwable $exception) {
            Log::warning('Unable to send report resolution notification.', [
                'report_id' => (string) $report->getKey(),
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
