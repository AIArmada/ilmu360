<?php

declare(strict_types=1);

namespace App\Features\Contributions\Services;

use App\Features\Contributions\Api\ContributionReviewAccess;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Support\ContributionModel;
use App\Shared\Auth\AccountDirectory;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final readonly class ContributionReviewAccessService implements ContributionReviewAccess
{
    public function __construct(private AccountDirectory $accounts) {}

    public function pendingRequestIds(string $reviewerId): array
    {
        if (! \App\Features\Events\Support\UrusEventVisibility::isUrusPanel()) {
            return $this->collectPendingRequestIds($this->reviewer($reviewerId));
        }

        $context = app(\App\Platform\Admin\Filament\UrusTenantContext::class);
        $tenant = $context->tenant();

        if (! $tenant instanceof \App\Platform\Admin\Filament\UrusTenant || ! $context->canAccessTenant($tenant)) {
            return [];
        }

        return $context->remember(
            'contribution-review-ids:'.$reviewerId.':'.$tenant->getKey(),
            fn (): array => $this->collectPendingRequestIds($this->reviewer($reviewerId)),
        );
    }

    /**
     * @return list<string>
     */
    private function collectPendingRequestIds(Authenticatable $actor): array
    {
        $query = $this->workspaceQuery(ContributionModel::query('contribution_request'));

        return array_values($query
            ->where('status', ContributionRequestStatus::Pending)
            ->with(['entity', 'proposer'])
            ->latest('created_at')
            ->orderByDesc('id')
            ->lazy(100)
            ->filter(static fn (Model $request): bool => Gate::forUser($actor)->allows('review', $request))
            ->map(static fn (Model $request): string => (string) $request->getKey())
            ->all());
    }

    public function pendingRequestIdsPage(string $reviewerId, int $page, int $perPage): array
    {
        $actor = $this->reviewer($reviewerId);
        $skip = ($page - 1) * $perPage;
        $ids = [];

        foreach ($this->workspaceQuery(ContributionModel::query('contribution_request'))
            ->where('status', ContributionRequestStatus::Pending)
            ->with(['entity', 'proposer'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->lazy(100) as $request) {
            if (! Gate::forUser($actor)->allows('review', $request)) {
                continue;
            }

            if ($skip > 0) {
                $skip--;

                continue;
            }

            if (count($ids) === $perPage) {
                return ['ids' => $ids, 'has_more' => true];
            }

            $ids[] = (string) $request->getKey();
        }

        return ['ids' => $ids, 'has_more' => false];
    }

    private function workspaceQuery(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        if (! \App\Features\Events\Support\UrusEventVisibility::isUrusPanel()) {
            return $query;
        }

        $context = app(\App\Platform\Admin\Filament\UrusTenantContext::class);
        $tenant = $context->tenant();

        if (! $tenant instanceof \App\Platform\Admin\Filament\UrusTenant || ! $context->canAccessTenant($tenant)) {
            return $query->whereRaw('1 = 0');
        }

        return app(ContributionWorkspaceQuery::class)->applyEntityScope($query, $tenant);
    }

    public function reviewableRequestId(string $reviewerId, string $requestId): string
    {
        abort_unless(Str::isUuid($requestId), 404);

        $actor = $this->reviewer($reviewerId);
        $request = ContributionModel::query('contribution_request')->with('entity')->findOrFail($requestId);

        abort_unless(Gate::forUser($actor)->allows('review', $request), 403);

        return (string) $request->getKey();
    }

    private function reviewer(string $reviewerId): Authenticatable
    {
        $actor = $this->accounts->resolveNotifiable($reviewerId);

        abort_unless($actor instanceof Authenticatable, 404);

        return $actor;
    }
}
