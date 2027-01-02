<?php

declare(strict_types=1);

namespace App\Features\Contributions\Api;

interface ContributionReviewAccess
{
    /** @return list<string> */
    public function pendingRequestIds(string $reviewerId): array;

    public function pendingRequestCount(string $reviewerId): int;

    /** @return array{ids: list<string>, has_more: bool} */
    public function pendingRequestIdsPage(string $reviewerId, int $page, int $perPage): array;

    public function reviewableRequestId(string $reviewerId, string $requestId): string;
}
