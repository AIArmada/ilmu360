<?php

declare(strict_types=1);

namespace App\Features\Reports\Persistence;

use App\Features\Reports\Contracts\ReportLifecycle as ReportLifecycleContract;
use App\Features\Reports\Models\Report;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final class ReportLifecycle implements ReportLifecycleContract
{
    private const string STATUS_OPEN = 'open';

    private const string STATUS_TRIAGED = 'triaged';

    private const string STATUS_RESOLVED = 'resolved';

    private const string STATUS_DISMISSED = 'dismissed';

    /**
     * Set the initial open state before persistence.
     */
    public function initialize(Report $report, string $status): void
    {
        if ($report->exists) {
            throw new LogicException('An existing report must use transitionStatus().');
        }

        if ($status !== self::STATUS_OPEN) {
            throw new InvalidArgumentException('A new report must start in the open status.');
        }

        $now = CarbonImmutable::now();

        $report->setAttribute('status', $status);
        $this->applyStatusTimestamp($report, $status, $now, true);
        $this->initializeLastStateChangeAt($report, $now);
    }

    /**
     * Validate and timestamp a caller-provided state before the first save.
     */
    public function preparePersistedStatus(Report $report, string $status): void
    {
        $this->assertValidStatus($status);

        $now = CarbonImmutable::now();

        $this->applyStatusTimestamp($report, $status, $now);
        $this->initializeLastStateChangeAt($report, $now);
    }

    /**
     * Transition the report and record the matching lifecycle timestamp.
     */
    public function transition(Report $report, string $status): void
    {
        if (! $report->exists) {
            throw new LogicException('A new report must use initializeStatus().');
        }

        $this->assertValidStatus($status);
        $currentStatus = $this->normalizeStatus($report->getAttribute('status'));

        if ($currentStatus === null) {
            throw new LogicException('A persisted report must have a valid status before it can transition.');
        }

        if ($currentStatus === $status) {
            $now = CarbonImmutable::now();
            $this->applyStatusTimestamp($report, $status, $now);
            $this->initializeLastStateChangeAt($report, $now);

            if ($report->isDirty()) {
                $this->persist($report);
            }

            return;
        }

        $now = CarbonImmutable::now();
        $report->setAttribute('status', $status);
        $this->applyStatusTimestamp($report, $status, $now, true);
        $report->setAttribute('last_state_change_at', $now);
        $this->persist($report);
    }

    public function persist(Report $report): void
    {
        if (! $report->save()) {
            throw new RuntimeException('Report was not persisted.');
        }
    }

    public function delete(Report $report): void
    {
        if ($report->delete() !== true) {
            throw new RuntimeException('Report was not deleted.');
        }
    }

    public function detachReporter(Report $report, string $reporterId): void
    {
        if (! Str::isUuid($reporterId)) {
            return;
        }

        $report->newQuery()->where('reporter_id', $reporterId)->update(['reporter_id' => null]);
    }

    public function detachHandler(Report $report, string $handlerId): void
    {
        if (! Str::isUuid($handlerId)) {
            return;
        }

        $report->newQuery()->where('handled_by', $handlerId)->update(['handled_by' => null]);
    }

    /**
     * @param  list<string>  $reportIds
     */
    public function restoreReporterLinks(Report $report, string $reporterId, array $reportIds): void
    {
        if (! Str::isUuid($reporterId)) {
            return;
        }

        foreach (array_chunk(array_values(array_unique(array_filter($reportIds, Str::isUuid(...)))), 500) as $batch) {
            $report->newQuery()
                ->whereKey($batch)
                ->whereNull('reporter_id')
                ->update(['reporter_id' => $reporterId]);
        }
    }

    /**
     * @param  list<string>  $reportIds
     */
    public function restoreHandlerLinks(Report $report, string $handlerId, array $reportIds): void
    {
        if (! Str::isUuid($handlerId)) {
            return;
        }

        foreach (array_chunk(array_values(array_unique(array_filter($reportIds, Str::isUuid(...)))), 500) as $batch) {
            $report->newQuery()
                ->whereKey($batch)
                ->whereNull('handled_by')
                ->update(['handled_by' => $handlerId]);
        }
    }

    private function initializeLastStateChangeAt(Report $report, CarbonImmutable $now): void
    {
        if ($report->getAttribute('last_state_change_at') === null) {
            $report->setAttribute('last_state_change_at', $now);
        }
    }

    private function assertValidStatus(string $status): void
    {
        if (! in_array($status, $this->validStatuses(), true)) {
            throw new InvalidArgumentException(sprintf('The report status [%s] is invalid.', $status));
        }
    }

    /**
     * @return list<string>
     */
    private function validStatuses(): array
    {
        return [
            self::STATUS_OPEN,
            self::STATUS_TRIAGED,
            self::STATUS_RESOLVED,
            self::STATUS_DISMISSED,
        ];
    }

    private function normalizeStatus(mixed $status): ?string
    {
        return is_string($status) && in_array($status, $this->validStatuses(), true) ? $status : null;
    }

    private function applyStatusTimestamp(Report $report, string $status, CarbonImmutable $at, bool $overwrite = false): void
    {
        $attribute = match ($status) {
            self::STATUS_OPEN => 'reported_at',
            self::STATUS_TRIAGED => 'reviewed_at',
            self::STATUS_RESOLVED => 'resolved_at',
            self::STATUS_DISMISSED => 'rejected_at',
            default => null,
        };

        if ($attribute === null) {
            return;
        }

        if ($overwrite || $report->getAttribute($attribute) === null) {
            $report->setAttribute($attribute, $at);
        }
    }
}
