<?php

declare(strict_types=1);

namespace App\Features\Reports\Actions;

use AIArmada\CommerceSupport\Features\Reporting\Actions\CreateReport;
use AIArmada\CommerceSupport\Features\Reporting\Actions\TransitionReport;
use AIArmada\CommerceSupport\Features\Reporting\Actions\UpdateReport;
use AIArmada\CommerceSupport\Features\Reporting\Api\ReportStatus;
use App\Features\Reports\Api\ReportSubjectResolver;
use App\Features\Reports\Models\Report;
use App\Models\User;
use App\Platform\Media\MediaCollectionSync;
use App\Platform\Media\MediaEvidence;
use App\Platform\Models\MorphModelResolver;
use App\Shared\Auth\AccountDirectory;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class SaveReportAction
{
    use AsAction;

    public function __construct(
        private ResolveReportCategoryOptionsAction $resolveReportCategoryOptionsAction,
        private ReportSubjectResolver $reportSubjects,
        private MediaCollectionSync $mediaCollectionSync,
        private AccountDirectory $accounts,
        private CreateReport $createReport,
        private UpdateReport $updateReport,
        private TransitionReport $transitionReport,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, string $actorId, ?Report $report = null): Report
    {
        if (! \Illuminate\Support\Str::isUuid($actorId)) {
            throw new AuthorizationException;
        }

        $actor = User::query()->findOrFail($actorId);

        return DB::transaction(function () use ($data, $actor, $report): Report {
            if ($report instanceof Report) {
                $report = Report::query()->whereKey($report->getKey())->lockForUpdate()->firstOrFail();
            }

            Gate::forUser($actor)->authorize($report instanceof Report ? 'update' : 'create', $report ?? Report::class);

            if (! $actor->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
                throw new AuthorizationException;
            }

            return $this->saveLocked($data, $actor, $report);
        });
    }

    /** @param array<string, mixed> $data */
    private function saveLocked(array $data, User $actor, ?Report $report): Report
    {
        $normalized = $this->normalize($data, $report);
        $status = ReportStatus::from($normalized['status']);
        $subjectClass = MorphModelResolver::resolve($normalized['reportable_type']);
        $subject = $subjectClass::query()->whereKey($normalized['reportable_id'])->lockForUpdate()->firstOrFail();
        $reporter = $normalized['reporter_id'] !== null ? User::query()->findOrFail((string) $normalized['reporter_id']) : null;
        $reviewer = $normalized['reviewed_by_id'] !== null ? User::query()->findOrFail((string) $normalized['reviewed_by_id']) : null;
        $content = ['report_type' => $normalized['report_type'], 'message' => $normalized['message']];

        if (! $report instanceof Report) {
            if ($status !== ReportStatus::Open) {
                throw ValidationException::withMessages(['status' => __('A new report must start in the open status.')]);
            }

            $saved = $this->createReport->execute($subject, $reporter, $content);

            if ($reviewer instanceof User || $normalized['resolution'] !== null) {
                $saved = $this->updateReport->execute((string) $saved->getKey(), $actor, $subject, $reporter, $content, $normalized['resolution'], $reviewer);
            }
        } else {
            $previousStatus = $report->status;
            $saved = $this->updateReport->execute(
                (string) $report->getKey(), $actor, $subject, $reporter, $content,
                $normalized['resolution'], $reviewer,
            );

            if ($previousStatus !== $status) {
                try {
                    if (! $this->transitionReport->execute((string) $saved->getKey(), $status, $actor, $normalized['resolution'])) {
                        throw new RuntimeException('Report transition was rejected.');
                    }
                } catch (DomainException $exception) {
                    throw ValidationException::withMessages(['status' => $exception->getMessage()]);
                }

                $saved->refresh();
            }
        }

        if (! $saved instanceof Report) {
            throw new RuntimeException('Expected the configured report model.');
        }

        $report = $saved;

        if (($data['clear_evidence'] ?? false) === true) {
            $this->mediaCollectionSync->clearCollection($report, MediaEvidence::COLLECTION);
        }

        $this->mediaCollectionSync->syncMultiple(
            $report,
            is_array($data['evidence'] ?? null) ? $data['evidence'] : null,
            MediaEvidence::COLLECTION,
            replace: is_array($data['evidence'] ?? null),
        );

        return $report->fresh(['reportable', 'reporter', 'reviewedBy', 'media']) ?? $report;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function normalize(array $data, ?Report $report = null): array
    {
        $creating = ! $report instanceof Report;
        $source = $report instanceof Report ? $report : new Report;

        $entityType = $this->normalizeEntityType(array_key_exists('reportable_type', $data) ? $data['reportable_type'] : $source->reportable_type);
        $entityId = $this->normalizeEntityId($entityType, array_key_exists('reportable_id', $data) ? $data['reportable_id'] : $source->reportable_id);

        return [
            'reportable_type' => $entityType,
            'reportable_id' => $entityId,
            'report_type' => $this->normalizeCategory($entityType, array_key_exists('report_type', $data) ? $data['report_type'] : $source->report_type),
            'message' => array_key_exists('message', $data)
                ? $this->normalizeOptionalString($data['message'], 'message', 2000)
                : $source->message,
            'reporter_id' => array_key_exists('reporter_id', $data)
                ? $this->normalizeOptionalUserKey($data['reporter_id'], 'reporter_id')
                : ($creating ? null : $source->reporter_id),
            'reviewed_by_id' => array_key_exists('reviewed_by_id', $data)
                ? $this->normalizeOptionalUserKey($data['reviewed_by_id'], 'reviewed_by_id')
                : ($creating ? null : $source->reviewed_by_id),
            'resolution' => array_key_exists('resolution', $data)
                ? $this->normalizeOptionalString($data['resolution'], 'resolution', 2000)
                : $source->resolution,
            'status' => array_key_exists('status', $data)
                ? $this->normalizeStatus($data['status'])
                : $this->normalizeStatus($source->status->value),
        ];
    }

    private function normalizeEntityType(mixed $value): string
    {
        $entityType = $this->normalizeRequiredString($value, 'reportable_type');

        if (! in_array($entityType, $this->reportSubjects->validKeys(), true)) {
            throw ValidationException::withMessages([
                'reportable_type' => __('The selected report entity type is invalid.'),
            ]);
        }

        return $entityType;
    }

    private function normalizeEntityId(string $entityType, mixed $value): string
    {
        $entityId = $this->normalizeRequiredString($value, 'reportable_id');

        if (! $this->reportSubjects->exists($entityType, $entityId)) {
            throw ValidationException::withMessages([
                'reportable_id' => __('The selected report entity is invalid.'),
            ]);
        }

        return $entityId;
    }

    private function normalizeCategory(string $entityType, mixed $value): string
    {
        $category = $this->normalizeRequiredString($value, 'report_type');

        if (! in_array($category, $this->resolveReportCategoryOptionsAction->validKeys($entityType), true)) {
            throw ValidationException::withMessages([
                'report_type' => __('The selected report category is invalid for this entity type.'),
            ]);
        }

        return $category;
    }

    private function normalizeStatus(mixed $value): string
    {
        $status = $value instanceof ReportStatus ? $value->value : $this->normalizeRequiredString($value, 'status');

        if (! in_array($status, [
            ReportStatus::Open->value,
            ReportStatus::Triaged->value,
            ReportStatus::Resolved->value,
            ReportStatus::Dismissed->value,
        ], true)) {
            throw ValidationException::withMessages([
                'status' => __('The selected report status is invalid.'),
            ]);
        }

        return $status;
    }

    private function normalizeOptionalUserKey(mixed $value, string $field): ?string
    {
        $userKey = $this->normalizeOptionalString($value, $field);

        if ($userKey === null) {
            return null;
        }

        if (! $this->accounts->exists($userKey)) {
            throw ValidationException::withMessages([
                $field => __('The selected user is invalid.'),
            ]);
        }

        return $userKey;
    }

    private function normalizeRequiredString(mixed $value, string $field): string
    {
        $normalized = $this->normalizeOptionalString($value, $field);

        if ($normalized === null) {
            throw ValidationException::withMessages([
                $field => __('This field is required.'),
            ]);
        }

        return $normalized;
    }

    private function normalizeOptionalString(mixed $value, string $field, ?int $maxLength = null): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw ValidationException::withMessages([$field => __('This field must be a string.')]);
        }

        $normalized = trim($value);

        if ($maxLength !== null && mb_strlen($normalized) > $maxLength) {
            throw ValidationException::withMessages([$field => __('This field may not exceed :max characters.', ['max' => $maxLength])]);
        }

        return $normalized !== '' ? $normalized : null;
    }
}
