<?php

declare(strict_types=1);

namespace App\Features\Contributions\Api;

/** Authorized reviewer lookups; never expose mutable request models across feature boundaries. */
interface ContributionReviewAccess
{
    /** @return list<string> */
    public function pendingRequestIds(string $reviewerId): array;

    /** @return array{ids: list<string>, has_more: bool} */
    public function pendingRequestIdsPage(string $reviewerId, int $page, int $perPage): array;

    /** Returns a reviewable request ID or rejects unauthorized review. */
    public function reviewableRequestId(string $reviewerId, string $requestId): string;
}
