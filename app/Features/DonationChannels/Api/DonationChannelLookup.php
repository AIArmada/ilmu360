<?php

declare(strict_types=1);

namespace App\Features\DonationChannels\Api;

use App\Features\Reports\Api\ReportSubject;

interface DonationChannelLookup
{
    public function findReportSubject(string $id): ?ReportSubject;

    /**
     * @param  list<string>  $ids
     * @return array<string, ReportSubject>
     */
    public function findReportSubjects(array $ids): array;

    public function resolveReportSubject(string $identifier): ?ReportSubject;
}
