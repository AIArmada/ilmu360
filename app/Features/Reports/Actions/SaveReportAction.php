<?php

declare(strict_types=1);

namespace App\Features\Reports\Actions;

use App\Features\Reports\Api\ReportSubjectResolver;
use App\Features\Reports\Contracts\ReportLifecycle;
use App\Features\Reports\Models\Report;
use App\Platform\Media\MediaCollectionSync;
use App\Platform\Media\MediaEvidence;
use App\Shared\Auth\AccountDirectory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class SaveReportAction
{
    use AsAction;

    public function __construct(
        private ResolveReportCategoryOptionsAction $resolveReportCategoryOptionsAction,
        private ReportSubjectResolver $reportSubjects,
        private MediaCollectionSync $mediaCollectionSync,
        private AccountDirectory $accounts,
        private ReportLifecycle $lifecycle,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?Report $report = null): Report
    {
        return DB::transaction(function () use ($data, $report): Report {
            if ($report instanceof Report) {
                $report = Report::query()->whereKey($report->getKey())->lockForUpdate()->firstOrFail();
            }

            return $this->saveLocked($data, $report);
        });
    }

    /** @param array<string, mixed> $data */
    private function saveLocked(array $data, ?Report $report): Report
    {
        $creating = ! $report instanceof Report;
        $report ??= new Report;

        $previousStatus = $creating ? null : $this->normalizeOptionalString($report->status);
        $normalized = $this->normalize($data, $creating ? null : $report);
        $status = (string) $normalized['status'];
        $fillable = $normalized;
        unset($fillable['status']);

        $report->fill($fillable);

        if ($creating) {
            if ($status !== Report::STATUS_OPEN) {
                throw ValidationException::withMessages([
                    'status' => __('A new report must start in the open status.'),
                ]);
            }

            $report->initializeStatus($status);
            $this->lifecycle->persist($report);
        } elseif ($previousStatus !== $status) {
            $report->transitionStatus($status);
        } else {
            $this->lifecycle->persist($report);
        }

        if (($data['clear_evidence'] ?? false) === true) {
            $this->mediaCollectionSync->clearCollection($report, MediaEvidence::COLLECTION);
        }

        $this->mediaCollectionSync->syncMultiple(
            $report,
            is_array($data['evidence'] ?? null) ? $data['evidence'] : null,
            MediaEvidence::COLLECTION,
            replace: is_array($data['evidence'] ?? null),
        );

        return $report->fresh(['entity', 'reporter', 'handler', 'media']) ?? $report;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function normalize(array $data, ?Report $report = null): array
    {
        $creating = ! $report instanceof Report;
        $source = $report instanceof Report ? $report : new Report;

        $entityType = $this->normalizeEntityType($data['entity_type'] ?? $source->entity_type ?? null);
        $entityId = $this->normalizeEntityId($entityType, $data['entity_id'] ?? $source->entity_id ?? null);

        return [
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'category' => $this->normalizeCategory($entityType, $data['category'] ?? $source->category ?? null),
            'description' => array_key_exists('description', $data)
                ? $this->normalizeOptionalString($data['description'])
                : $source->description,
            'reporter_id' => array_key_exists('reporter_id', $data)
                ? $this->normalizeOptionalUserKey($data['reporter_id'], 'reporter_id')
                : ($creating ? null : $source->reporter_id),
            'handled_by' => array_key_exists('handled_by', $data)
                ? $this->normalizeOptionalUserKey($data['handled_by'], 'handled_by')
                : ($creating ? null : $source->handled_by),
            'resolution_note' => array_key_exists('resolution_note', $data)
                ? $this->normalizeOptionalString($data['resolution_note'])
                : $source->resolution_note,
            'status' => array_key_exists('status', $data)
                ? $this->normalizeStatus($data['status'])
                : $this->normalizeStatus($source->status ?? ($creating ? 'open' : null)),
        ];
    }

    private function normalizeEntityType(mixed $value): string
    {
        $entityType = $this->normalizeRequiredString($value, 'entity_type');

        if (! in_array($entityType, $this->reportSubjects->validKeys(), true)) {
            throw ValidationException::withMessages([
                'entity_type' => __('The selected report entity type is invalid.'),
            ]);
        }

        return $entityType;
    }

    private function normalizeEntityId(string $entityType, mixed $value): string
    {
        $entityId = $this->normalizeRequiredString($value, 'entity_id');

        if (! $this->reportSubjects->exists($entityType, $entityId)) {
            throw ValidationException::withMessages([
                'entity_id' => __('The selected report entity is invalid.'),
            ]);
        }

        return $entityId;
    }

    private function normalizeCategory(string $entityType, mixed $value): string
    {
        $category = $this->normalizeRequiredString($value, 'category');

        if (! in_array($category, $this->resolveReportCategoryOptionsAction->validKeys($entityType), true)) {
            throw ValidationException::withMessages([
                'category' => __('The selected report category is invalid for this entity type.'),
            ]);
        }

        return $category;
    }

    private function normalizeStatus(mixed $value): string
    {
        $status = $this->normalizeRequiredString($value, 'status');

        if (! in_array($status, [
            Report::STATUS_OPEN,
            Report::STATUS_TRIAGED,
            Report::STATUS_RESOLVED,
            Report::STATUS_DISMISSED,
        ], true)) {
            throw ValidationException::withMessages([
                'status' => __('The selected report status is invalid.'),
            ]);
        }

        return $status;
    }

    private function normalizeOptionalUserKey(mixed $value, string $field): ?string
    {
        $userKey = $this->normalizeOptionalString($value);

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
        $normalized = $this->normalizeOptionalString($value);

        if ($normalized === null) {
            throw ValidationException::withMessages([
                $field => __('This field is required.'),
            ]);
        }

        return $normalized;
    }

    private function normalizeOptionalString(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : null;
    }
}
