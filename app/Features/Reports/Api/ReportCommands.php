<?php

declare(strict_types=1);

namespace App\Features\Reports\Api;

use App\Shared\Auth\AccountActor;

interface ReportCommands
{
    public function submit(SubmitReportInput $input): ReportSnapshot;

    public function save(SaveReportInput $input): ReportSnapshot;

    public function triage(TriageReportInput $input): ReportSnapshot;

    public function delete(string $reportId, AccountActor $actor): void;

    /** @return array{reporter: list<string>, handler: list<string>} */
    public function actorLinks(string $accountId): array;

    public function detachActor(string $accountId): void;

    /** @param array{reporter: list<string>, handler: list<string>} $snapshot */
    public function restoreActorLinks(string $accountId, array $snapshot): void;
}
