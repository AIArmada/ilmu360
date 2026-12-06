<?php

declare(strict_types=1);

namespace App\Features\Reports\Actions;

use AIArmada\CommerceSupport\Features\Reporting\Actions\CreateReport;
use App\Features\Events\Api\EventModeration;
use App\Features\Reports\Api\ReportSubject;
use App\Features\Reports\Api\ReportSubjectType;
use App\Features\Reports\Models\Report;
use App\Models\User;
use App\Platform\Media\MediaCollectionSync;
use App\Platform\Media\MediaEvidence;
use App\Platform\Models\MorphModelResolver;
use App\Shared\Auth\AccountActor;
use App\Shared\Signals\SignalRecorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

class SubmitReportAction
{
    use AsAction;

    public function __construct(
        private readonly EventModeration $eventModeration,
        private readonly SignalRecorder $signals,
        private readonly MediaCollectionSync $mediaCollectionSync,
        private readonly CreateReport $createReport,
        private readonly ResolveReportCategoryOptionsAction $categoryOptions,
    ) {}

    /**
     * @param  array<int, UploadedFile>|null  $evidence
     */
    public function handle(
        ReportSubject $subject,
        ?AccountActor $reporter,
        string $reporterFingerprint,
        string $category,
        ?string $description = null,
        ?Request $request = null,
        ?array $evidence = null,
    ): Report {
        if (! Str::isUuid($subject->id)) {
            throw ValidationException::withMessages(['entity_id' => __('The selected report entity is invalid.')]);
        }

        Validator::make([
            'category' => $category,
            'description' => $description,
            'evidence' => $evidence,
        ], [
            'category' => ['required', Rule::in($this->categoryOptions->validKeys($subject->type->value))],
            'description' => ['required_if:category,other', 'nullable', 'string', 'max:2000'],
            'evidence' => ['nullable', 'array', 'max:'.MediaEvidence::MAX_FILES],
            'evidence.*' => ['file', MediaEvidence::mimeRule(), 'max:'.MediaEvidence::maxFileSizeKb()],
        ])->validate();

        return DB::transaction(function () use ($subject, $reporter, $reporterFingerprint, $category, $description, $request, $evidence): Report {
            $subjectClass = MorphModelResolver::resolve($subject->type->value);
            $target = $subjectClass::query()->whereKey($subject->id)->lockForUpdate()->firstOrFail();

            return $this->submitLocked($target, $subject, $reporter, $reporterFingerprint, $category, $description, $request, $evidence);
        });
    }

    /** @param array<int, UploadedFile>|null $evidence */
    private function submitLocked(Model $target, ReportSubject $subject, ?AccountActor $reporter, string $reporterFingerprint, string $category, ?string $description, ?Request $request, ?array $evidence): Report
    {
        $existingReport = Report::query()
            ->where('reportable_type', $subject->type->value)
            ->where('reportable_id', $subject->id)
            ->where(function (Builder $query) use ($reporterFingerprint, $reporter): void {
                $query->where('reporter_fingerprint', $reporterFingerprint);

                if ($reporter instanceof AccountActor) {
                    $query->orWhere(fn (Builder $account) => $account
                        ->where('reporter_type', $reporter->actorType())
                        ->where('reporter_id', $reporter->actorId()));
                }
            })
            ->where('created_at', '>=', now()->subDay())
            ->exists();

        if ($existingReport) {
            throw new RuntimeException('duplicate_report');
        }

        $account = $reporter instanceof AccountActor ? User::query()->findOrFail($reporter->actorId()) : null;
        $report = $this->createReport->execute(
            $target,
            $account,
            ['report_type' => $category, 'message' => $description],
            reporterFingerprint: $reporterFingerprint,
        );

        if (! $report instanceof Report) {
            throw new RuntimeException('Expected the configured report model.');
        }

        $this->mediaCollectionSync->syncMultiple($report, $evidence, MediaEvidence::COLLECTION);

        $signalRequest = $request ?? request();
        $signalUser = $signalRequest->user();

        $this->signals->record(
            eventName: 'report.submitted',
            eventCategory: 'moderation',
            actorId: $signalUser instanceof AccountActor ? $signalUser->actorId() : null,
            properties: [
                'report_id' => (string) $report->getKey(),
                'entity_type' => (string) $report->reportable_type,
                'entity_id' => (string) $report->reportable_id,
                'category' => (string) $report->report_type,
                'status' => $report->status->value,
            ],
            request: $signalRequest,
            anonymousId: (string) $report->reporter_fingerprint,
        );

        if (in_array($category, ['donation_scam', 'fake_person', 'fake_institution', 'fake_reference'], true)) {
            $this->handleHighRiskReport($subject, $report);
        }

        $this->checkEscalationThreshold($subject);

        return $report;
    }

    private function handleHighRiskReport(ReportSubject $subject, Report $report): void
    {
        if ($subject->type !== ReportSubjectType::Event) {
            return;
        }

        $this->eventModeration->remoderateIfApproved($subject->id, 'High-risk report: '.$report->report_type);
    }

    private function checkEscalationThreshold(ReportSubject $subject): void
    {
        if ($subject->type !== ReportSubjectType::Event) {
            return;
        }

        $recentReportCount = Report::query()
            ->where('reportable_type', $subject->type->value)
            ->where('reportable_id', $subject->id)
            ->where('created_at', '>=', now()->subDay())
            ->whereNotNull('reporter_fingerprint')
            ->distinct()
            ->count('reporter_fingerprint');

        if ($recentReportCount < 2) {
            return;
        }

        $this->eventModeration->remoderateIfApproved($subject->id, 'Escalated due to multiple reports within 24 hours.');
    }
}
