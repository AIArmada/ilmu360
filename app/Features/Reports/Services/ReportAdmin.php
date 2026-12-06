<?php

declare(strict_types=1);

namespace App\Features\Reports\Services;

use App\Features\Reports\Actions\ResolveReportCategoryOptionsAction;
use App\Features\Reports\Actions\SaveReportAction;
use App\Features\Reports\Api\ReportAdminContract;
use App\Features\Reports\Api\ReportCommands as ReportCommandsContract;
use App\Features\Reports\Api\ReportSnapshot;
use App\Features\Reports\Api\ReportSubjectResolver;
use App\Features\Reports\Api\SaveReportInput;
use App\Features\Reports\Models\Report;
use App\Platform\Admin\Concerns\BuildsAdminFieldMetadata;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final readonly class ReportAdmin implements ReportAdminContract
{
    use BuildsAdminFieldMetadata;

    public function __construct(
        private ReportCommandsContract $commands,
        private SaveReportAction $saveReportAction,
        private ResolveReportCategoryOptionsAction $resolveReportCategoryOptionsAction,
        private ReportSubjectResolver $reportSubjects,
    ) {}

    public function fields(): array
    {
        return [
            $this->field('reportable_type', 'string', required: true, default: 'event', allowedValues: $this->reportSubjects->validKeys(), meta: [
                'mutation_semantics' => 'replace_scalar',
                'paired_with' => 'reportable_id',
            ]),
            $this->field('reportable_id', 'string', required: true, meta: [
                'mutation_semantics' => 'replace_scalar',
                'paired_with' => 'reportable_type',
                'relation_lookup' => 'resolved_from_reportable_type',
            ]),
            $this->field('report_type', 'string', required: true, default: 'wrong_info', allowedValues: $this->resolveReportCategoryOptionsAction->validKeys(), meta: [
                'mutation_semantics' => 'replace_scalar',
                'allowed_values_resolved_from' => 'reportable_type',
            ]),
            $this->field('message', 'string', required: false, maxLength: 2000, meta: $this->trimmedStringMutationMeta()),
            $this->field('status', 'string', required: true, default: 'open', allowedValues: ['open', 'triaged', 'resolved', 'dismissed']),
            $this->field('reporter_id', 'string', required: false, meta: $this->nullableRelationScalarMeta('users')),
            $this->field('reviewed_by_id', 'string', required: false, meta: $this->nullableRelationScalarMeta('users')),
            $this->field('resolution', 'string', required: false, maxLength: 2000, meta: $this->trimmedStringMutationMeta()),
            $this->field('evidence', 'array<file>', required: false, acceptedMimeTypes: $this->evidenceMimeTypes(), maxFileSizeKb: $this->maxUploadSizeKb(), maxFiles: 8, meta: $this->multipleMediaFieldMutationMeta('clear_evidence', explicitNull: 'preserve_existing_collection')),
            $this->field('clear_evidence', 'boolean', required: false, default: false),
        ];
    }

    public function rules(bool $updating = false): array
    {
        $required = $updating ? 'required' : 'required';
        $maxUploadSize = 'max:'.$this->maxUploadSizeKb();

        return [
            'reportable_type' => [$required, 'string', Rule::in($this->reportSubjects->validKeys())],
            'reportable_id' => [$required, 'uuid'],
            'report_type' => [$required, 'string', Rule::in($this->resolveReportCategoryOptionsAction->validKeys())],
            'message' => ['nullable', 'string', 'max:2000', 'required_if:report_type,other'],
            'status' => [$required, Rule::in(['open', 'triaged', 'resolved', 'dismissed'])],
            'reporter_id' => ['nullable', 'uuid', 'exists:users,id'],
            'reviewed_by_id' => ['nullable', 'uuid', 'exists:users,id'],
            'resolution' => ['nullable', 'string', 'max:2000'],
            'evidence' => ['nullable', 'array', 'max:8'],
            'evidence.*' => ['file', 'mimetypes:image/jpeg,image/png,image/webp,application/pdf', $maxUploadSize],
            'clear_evidence' => ['sometimes', 'boolean'],
        ];
    }

    public function createDefaults(): array
    {
        return [
            'reportable_type' => 'event',
            'reportable_id' => null,
            'report_type' => 'wrong_info',
            'message' => null,
            'status' => 'open',
            'reporter_id' => null,
            'reviewed_by_id' => null,
            'resolution' => null,
            'clear_evidence' => false,
        ];
    }

    public function defaultsFor(string $reportId): array
    {
        if (! Str::isUuid($reportId)) {
            throw (new ModelNotFoundException)->setModel(Report::class, [$reportId]);
        }

        $record = Report::query()->findOrFail($reportId);

        return [
            'reportable_type' => (string) $record->reportable_type,
            'reportable_id' => (string) $record->reportable_id,
            'report_type' => (string) $record->report_type,
            'message' => $record->message,
            'status' => $record->status->value,
            'reporter_id' => $record->reporter_id !== null ? (string) $record->reporter_id : null,
            'reviewed_by_id' => $record->reviewed_by_id !== null ? (string) $record->reviewed_by_id : null,
            'resolution' => $record->resolution,
            'clear_evidence' => false,
        ];
    }

    public function normalize(array $payload, ?string $reportId = null): array
    {
        if ($reportId !== null && ! Str::isUuid($reportId)) {
            throw (new ModelNotFoundException)->setModel(Report::class, [$reportId]);
        }

        $report = $reportId !== null ? Report::query()->findOrFail($reportId) : null;

        return array_merge($payload, $this->saveReportAction->normalize($payload, $report));
    }

    public function save(array $payload, string $actorId, ?string $reportId = null): ReportSnapshot
    {
        return $this->commands->save(new SaveReportInput($payload, $actorId, $reportId));
    }

    /**
     * @return list<string>
     */
    private function evidenceMimeTypes(): array
    {
        return ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
    }
}
