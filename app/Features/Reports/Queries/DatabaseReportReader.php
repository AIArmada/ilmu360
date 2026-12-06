<?php

declare(strict_types=1);

namespace App\Features\Reports\Queries;

use AIArmada\CommerceSupport\Features\Reporting\Api\ReportStatus;
use App\Features\Reports\Actions\ResolveReportCategoryOptionsAction;
use App\Features\Reports\Api\ReportPage;
use App\Features\Reports\Api\ReportReader;
use App\Features\Reports\Api\ReportSnapshot;
use App\Features\Reports\Api\ReportSubjectResolver;
use App\Features\Reports\Models\Report;
use App\Features\Reports\Support\ReportPresenter;
use App\Platform\Models\MorphModelResolver;
use App\Shared\Auth\UserMorphType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

final readonly class DatabaseReportReader implements ReportReader
{
    public function __construct(
        private ReportSubjectResolver $subjects,
        private ResolveReportCategoryOptionsAction $categories,
        private UserMorphType $userMorphType,
    ) {}

    public function find(string $reportId): ?ReportSnapshot
    {
        $report = $this->query()->find($reportId);

        return $report instanceof Report ? $this->snapshot($report) : null;
    }

    public function forReporter(string $reporterId, ?int $limit = null): array
    {
        $query = $this->reporterQuery($reporterId)->latest('created_at');

        if ($limit !== null) {
            $query->limit($limit);
        }

        return array_values($query->get()
            ->map(fn (Report $report): ReportSnapshot => $this->snapshot($report))
            ->all());
    }

    public function pageForReporter(
        string $reporterId,
        int $perPage = 5,
        int $page = 1,
        ?string $status = null,
        ?string $search = null,
    ): ReportPage {
        $perPage = max($perPage, 1);
        $page = max($page, 1);
        $query = $this->reporterQuery($reporterId);
        $this->applyStatusFilter($query, $status);
        $this->applySearch($query, $search);
        $total = (clone $query)->count();

        $items = $query->latest('created_at')
            ->forPage($page, $perPage)
            ->get()
            ->map(fn (Report $report): ReportSnapshot => $this->snapshot($report))
            ->all();

        $lastPage = max((int) ceil($total / $perPage), 1);

        return new ReportPage(
            items: array_values($items),
            total: $total,
            perPage: $perPage,
            currentPage: $page,
            lastPage: $lastPage,
        );
    }

    public function countsByStatusForReporter(string $reporterId): array
    {
        $rows = Report::query()
            ->where('reporter_type', $this->userMorphType->morphClass())->where('reporter_id', $reporterId)
            ->select('status')
            ->selectRaw('count(*) as aggregate')
            ->groupBy('status')
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $counts[$row->status->value] = (int) $row->getAttribute('aggregate');
        }

        return $counts;
    }

    /**
     * @param  Builder<Report>  $query
     */
    private function applyStatusFilter(Builder $query, ?string $status): void
    {
        $normalizedStatus = $status !== null ? trim($status) : '';

        if ($normalizedStatus === '' || $normalizedStatus === 'all') {
            return;
        }

        if (in_array($normalizedStatus, [
            ReportStatus::Open->value,
            ReportStatus::Triaged->value,
            ReportStatus::Resolved->value,
            ReportStatus::Dismissed->value,
        ], true)) {
            $query->where('status', $normalizedStatus);
        }
    }

    /**
     * @param  Builder<Report>  $query
     */
    private function applySearch(Builder $query, ?string $search): void
    {
        $term = trim((string) $search);

        if ($term === '') {
            return;
        }

        $pattern = "%{$term}%";

        $query->where(function (Builder $searchQuery) use ($pattern): void {
            $searchQuery
                ->whereLike('message', $pattern)
                ->orWhereLike('report_type', $pattern)
                ->orWhereLike('title', $pattern);

            $columns = $this->subjectTitleColumns();

            if ($columns === []) {
                return;
            }

            $searchQuery->orWhereHasMorph(
                'reportable',
                array_keys($columns),
                function (Builder $entityQuery, string $type) use ($columns, $pattern): void {
                    $entityQuery->where(function (Builder $titleQuery) use ($columns, $type, $pattern): void {
                        foreach ($columns[$type] ?? [] as $column) {
                            $titleQuery->orWhereLike($column, $pattern);
                        }
                    });
                },
            );
        });
    }

    /**
     * Searchable title columns for the morph aliases reporters can target.
     *
     * @return array<class-string, list<string>>
     */
    private function subjectTitleColumns(): array
    {
        $aliases = [
            'institution' => ['name'],
            'person' => ['name'],
            'reference' => ['title'],
            'event' => ['title'],
        ];

        $columns = [];

        foreach ($aliases as $alias => $titleColumns) {
            $modelClass = MorphModelResolver::tryResolve($alias);

            if ($modelClass !== null) {
                $columns[$modelClass] = $titleColumns;
            }
        }

        return $columns;
    }

    public function openEntityIds(string $entityType): array
    {
        return array_values(Report::query()
            ->where('status', ReportStatus::Open->value)
            ->where('reportable_type', $entityType)
            ->distinct()
            ->pluck('reportable_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->unique()
            ->all());
    }

    public function reporterReportIds(string $reporterId): array
    {
        return array_values(Report::query()
            ->where('reporter_type', $this->userMorphType->morphClass())->where('reporter_id', $reporterId)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function handlerReportIds(string $handlerId): array
    {
        return array_values(Report::query()
            ->where('reviewed_by_type', $this->userMorphType->morphClass())->where('reviewed_by_id', $handlerId)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * @return Builder<Report>
     */
    private function query(): Builder
    {
        return Report::query()->with(['reportable']);
    }

    /**
     * @return Builder<Report>
     */
    private function reporterQuery(string $reporterId): Builder
    {
        return $this->query()->where('reporter_type', $this->userMorphType->morphClass())->where('reporter_id', $reporterId);
    }

    private function snapshot(Report $report): ReportSnapshot
    {
        $entityType = (string) $report->reportable_type;
        $category = (string) $report->report_type;

        return new ReportSnapshot(
            id: (string) $report->getKey(),
            entityType: $entityType,
            entityId: (string) $report->reportable_id,
            category: $category,
            description: $report->message,
            status: $report->status->value,
            resolutionNote: $report->resolution,
            reporterId: $report->reporter_id !== null ? (string) $report->reporter_id : null,
            handledBy: $report->reviewed_by_id !== null ? (string) $report->reviewed_by_id : null,
            reportedAt: $report->reported_at,
            createdAt: $report->created_at?->toImmutable(),
            entityTitle: ReportPresenter::entityTitle($report),
            entityLabel: $this->subjects->label($entityType),
            categoryLabel: $this->categories->handle($entityType)[$category] ?? Str::headline($category),
        );
    }
}
