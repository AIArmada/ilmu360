<?php

declare(strict_types=1);

namespace App\Features\Contributions\Services;

use App\Features\Contributions\Api\ContributionReviewAccess;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Contributions\Support\ContributionModel;
use App\Models\User;
use App\Platform\Admin\Filament\UrusTenant;
use App\Platform\Admin\Filament\UrusTenantContext;
use App\Shared\Auth\AccountDirectory;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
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

        $context = app(UrusTenantContext::class);
        $tenant = $context->tenant();

        if (! $tenant instanceof UrusTenant || ! $context->canAccessTenant($tenant)) {
            return [];
        }

        return $context->remember(
            'contribution-review-ids:'.$reviewerId.':'.$tenant->getKey(),
            function () use ($reviewerId, $tenant): array {
                $actor = $this->reviewer($reviewerId);

                return $actor instanceof User
                    ? $this->collectUrusPendingRequestIds($actor, $tenant)
                    : [];
            },
        );
    }

    public function pendingRequestCount(string $reviewerId): int
    {
        if (! \App\Features\Events\Support\UrusEventVisibility::isUrusPanel()) {
            return count($this->pendingRequestIds($reviewerId));
        }

        $context = app(UrusTenantContext::class);
        $tenant = $context->tenant();

        if (! $tenant instanceof UrusTenant || ! $context->canAccessTenant($tenant)) {
            return 0;
        }

        return $context->remember(
            'contribution-review-count:'.$reviewerId.':'.$tenant->getKey(),
            function () use ($reviewerId, $tenant): int {
                $actor = $this->reviewer($reviewerId);

                if (! $actor instanceof User) {
                    return 0;
                }

                return app(ContributionWorkspaceQuery::class)
                    ->applyReviewableScope($this->contributionRequestQuery(), $actor, $tenant)
                    ->count();
            },
        );
    }

    /**
     * @return list<string>
     */
    private function collectUrusPendingRequestIds(User $actor, UrusTenant $tenant): array
    {
        $ids = app(ContributionWorkspaceQuery::class)
            ->applyReviewableScope($this->contributionRequestQuery(), $actor, $tenant)
            ->latest('created_at')
            ->orderByDesc('id')
            ->pluck('id')
            ->all();

        return array_values(array_map(static fn (mixed $id): string => (string) $id, $ids));
    }

    /**
     * @return Builder<ContributionRequest>
     */
    private function contributionRequestQuery(): Builder
    {
        /** @var Builder<ContributionRequest> $query */
        $query = ContributionModel::query('contribution_request');

        return $query;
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
        if (\App\Features\Events\Support\UrusEventVisibility::isUrusPanel()) {
            $context = app(UrusTenantContext::class);
            $tenant = $context->tenant();
            $actor = $this->reviewer($reviewerId);

            if (! $tenant instanceof UrusTenant || ! $context->canAccessTenant($tenant) || ! $actor instanceof User) {
                return ['ids' => [], 'has_more' => false];
            }

            $skip = max(0, ($page - 1) * $perPage);
            $ids = app(ContributionWorkspaceQuery::class)
                ->applyReviewableScope($this->contributionRequestQuery(), $actor, $tenant)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->skip($skip)
                ->take($perPage + 1)
                ->pluck('id')
                ->all();
            $ids = array_values(array_map(static fn (mixed $id): string => (string) $id, $ids));

            $hasMore = count($ids) > $perPage;

            return [
                'ids' => array_slice($ids, 0, $perPage),
                'has_more' => $hasMore,
            ];
        }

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

    private function workspaceQuery(Builder $query): Builder
    {
        if (! \App\Features\Events\Support\UrusEventVisibility::isUrusPanel()) {
            return $query;
        }

        $context = app(UrusTenantContext::class);
        $tenant = $context->tenant();

        if (! $tenant instanceof UrusTenant || ! $context->canAccessTenant($tenant)) {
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
