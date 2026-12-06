<?php

declare(strict_types=1);

namespace App\Features\Reports\Services;

use AIArmada\CommerceSupport\Features\Reporting\Actions\DeleteReports;
use AIArmada\CommerceSupport\Features\Reporting\Actions\ManageReportActorLifecycleAction;
use App\Features\Reports\Actions\SaveReportAction;
use App\Features\Reports\Actions\SubmitReportAction;
use App\Features\Reports\Actions\TriageReportAction;
use App\Features\Reports\Api\ReportCommands as ReportCommandsContract;
use App\Features\Reports\Api\ReportReader;
use App\Features\Reports\Api\ReportSnapshot;
use App\Features\Reports\Api\ReportSubject;
use App\Features\Reports\Api\ReportSubjectResolver;
use App\Features\Reports\Api\SaveReportInput;
use App\Features\Reports\Api\SubmitReportInput;
use App\Features\Reports\Api\TriageReportInput;
use App\Features\Reports\Models\Report;
use App\Models\User;
use App\Shared\Auth\AccountActor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class ReportCommands implements ReportCommandsContract
{
    public function __construct(
        private ReportReader $reader,
        private DeleteReports $deleteReports,
        private ManageReportActorLifecycleAction $lifecycle,
        private ReportSubjectResolver $reportSubjects,
        private SaveReportAction $saveReportAction,
        private SubmitReportAction $submitReportAction,
        private TriageReportAction $triageReportAction,
    ) {}

    public function submit(SubmitReportInput $input): ReportSnapshot
    {
        $subject = $this->reportSubjects->find($input->entityType, $input->entityId);

        if (! $subject instanceof ReportSubject) {
            throw new RuntimeException('report_subject_not_found');
        }

        $report = $this->submitReportAction->handle(
            $subject,
            $input->reporter,
            $input->reporterFingerprint,
            $input->category,
            $input->description,
            null,
            $input->evidence,
        );

        return $this->snapshot($report);
    }

    public function save(SaveReportInput $input): ReportSnapshot
    {
        if ($input->reportId !== null && ! Str::isUuid($input->reportId)) {
            throw (new ModelNotFoundException)->setModel(Report::class, [$input->reportId]);
        }

        $report = $input->reportId !== null
            ? Report::query()->findOrFail($input->reportId)
            : null;

        $saved = $this->saveReportAction->handle($input->attributes, $input->actorId, $report);

        return $this->snapshot($saved);
    }

    public function triage(TriageReportInput $input): ReportSnapshot
    {
        $report = $this->triageReportAction->handle(
            $input->reportId,
            $input->action,
            $input->resolutionNote,
            $input->actor,
        );

        return $this->snapshot($report);
    }

    public function delete(string $reportId, AccountActor $actor): void
    {
        if (! $actor instanceof User) {
            throw new AuthorizationException;
        }

        $this->deleteReports->execute([$reportId], $actor);
    }

    public function actorLinks(string $accountId): array
    {
        return $this->lifecycle->snapshot(User::query()->findOrFail($accountId));
    }

    public function detachActor(string $accountId): void
    {
        $this->lifecycle->detach(User::query()->findOrFail($accountId));
    }

    public function restoreActorLinks(string $accountId, array $snapshot): void
    {
        $this->lifecycle->restore(User::query()->findOrFail($accountId), $snapshot);
    }

    private function snapshot(Report $report): ReportSnapshot
    {
        return $this->reader->find((string) $report->getKey())
            ?? throw new RuntimeException('Saved report could not be reloaded.');
    }
}
