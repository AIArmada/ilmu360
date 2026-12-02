<?php

declare(strict_types=1);

namespace App\Features\Reports\Support;

use App\Features\Reports\Api\ReportSubject;
use App\Features\Reports\Api\ReportSubjectResolver;
use App\Features\Reports\Models\Report;
use WeakMap;

class ReportPresenter
{
    /** @var WeakMap<Report, ReportSubject|null> */
    private WeakMap $resolvedSubjects;

    public function __construct()
    {
        $this->resolvedSubjects = new WeakMap;
    }

    public static function entityTitle(Report $report): string
    {
        $subject = self::resolve($report);

        return $subject->title ?? (string) $report->entity_id;
    }

    public static function entityAdminUrl(Report $report): ?string
    {
        return self::resolve($report)?->adminUrl;
    }

    /** @param iterable<Report> $reports */
    public function preload(iterable $reports): void
    {
        $groups = [];

        foreach ($reports as $report) {
            $groups[(string) $report->entity_type][] = $report;
        }

        $resolver = app(ReportSubjectResolver::class);

        foreach ($groups as $type => $records) {
            $ids = array_map(static fn (Report $report): string => (string) $report->entity_id, $records);
            $subjects = $resolver->findMany($type, $ids);

            foreach ($records as $report) {
                $this->resolvedSubjects[$report] = $subjects[(string) $report->entity_id] ?? null;
            }
        }
    }

    private static function resolve(Report $report): ?ReportSubject
    {
        $presenter = app(self::class);

        if ($presenter->resolvedSubjects->offsetExists($report)) {
            return $presenter->resolvedSubjects[$report];
        }

        return $presenter->resolvedSubjects[$report] = app(ReportSubjectResolver::class)->find(
            (string) $report->entity_type,
            (string) $report->entity_id,
        );
    }
}
