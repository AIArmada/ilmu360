<?php

declare(strict_types=1);

namespace App\Features\Contributions\Services;

use AIArmada\Organizations\Models\Organization;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Models\Event;
use App\Features\Events\Support\UrusEventVisibility;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Models\User;
use App\Platform\Admin\Filament\UrusTenant;
use App\Platform\Admin\Filament\UrusTenantContext;
use Illuminate\Database\Eloquent\Builder;

final class ContributionWorkspaceQuery
{
    /**
     * @param  Builder<ContributionRequest>  $query
     * @return Builder<ContributionRequest>
     */
    public function applyReviewableScope(Builder $query, User $reviewer, UrusTenant $tenant): Builder
    {
        $context = app(UrusTenantContext::class);

        if (! $context->canAccessFor($reviewer, $tenant)
            || ! $context->canForActor(
                $reviewer,
                $tenant->subjectType(),
                $tenant->subjectId(),
                $tenant->subjectType()->value.'.update',
            )) {
            return $query->whereRaw('1 = 0');
        }

        $this->applyEntityScope($query, $tenant);

        $table = (new ContributionRequest)->getTable();
        $query
            ->where("{$table}.status", ContributionRequestStatus::Pending->value)
            ->where("{$table}.type", ContributionRequestType::Update->value)
            ->where("{$table}.proposer_id", '!=', (string) $reviewer->getKey());

        if ($tenant->subjectType() !== MemberSubjectType::Person) {
            return $query;
        }

        $eventType = (new Event)->getMorphClass();
        $personType = (new Person)->getMorphClass();
        $organizerEventIds = UrusEventVisibility::applyToEventQuery(Event::query()->select('events.id'), $reviewer, $tenant)
            ->whereHas('involvements', static function (Builder $involvement) use ($tenant, $personType): void {
                $involvement
                    ->where('role_code', 'organizer')
                    ->where('is_primary', true)
                    ->where('involveable_type', $personType)
                    ->where('involveable_id', $tenant->subjectId());
            });

        return $query->where(static function (Builder $entityScope) use ($table, $tenant, $eventType, $personType, $organizerEventIds): void {
            $entityScope
                ->where(static function (Builder $direct) use ($table, $tenant, $personType): void {
                    $direct
                        ->where("{$table}.entity_type", $personType)
                        ->where("{$table}.entity_id", $tenant->subjectId());
                })
                ->orWhere(static function (Builder $eventScope) use ($table, $eventType, $organizerEventIds): void {
                    $eventScope
                        ->where("{$table}.entity_type", $eventType)
                        ->whereIn("{$table}.entity_id", $organizerEventIds);
                });
        });
    }

    /**
     * @param  Builder<ContributionRequest>  $query
     * @return Builder<ContributionRequest>
     */
    public function applyEntityScope(Builder $query, UrusTenant $tenant): Builder
    {
        $table = (new ContributionRequest)->getTable();
        $entityTypeColumn = "{$table}.entity_type";
        $entityIdColumn = "{$table}.entity_id";
        $eventType = (new Event)->getMorphClass();

        return $query->where(static function (Builder $scope) use ($tenant, $entityTypeColumn, $entityIdColumn, $eventType): void {
            $subjectId = $tenant->subjectId();

            match ($tenant->subjectType()) {
                MemberSubjectType::Institution => $scope
                    ->where(static function (Builder $direct) use ($entityTypeColumn, $entityIdColumn, $subjectId): void {
                        $direct->where($entityTypeColumn, (new Institution)->getMorphClass())
                            ->where($entityIdColumn, $subjectId);
                    })
                    ->orWhere(static function (Builder $eventScope) use ($entityTypeColumn, $entityIdColumn, $eventType, $tenant): void {
                        $eventScope->where($entityTypeColumn, $eventType)
                            ->whereIn(
                                $entityIdColumn,
                                UrusEventVisibility::applyToEventQuery(Event::query()->select('events.id'), null, $tenant),
                            );
                    }),
                MemberSubjectType::Person => $scope
                    ->where(static function (Builder $direct) use ($entityTypeColumn, $entityIdColumn, $subjectId): void {
                        $direct->where($entityTypeColumn, (new Person)->getMorphClass())
                            ->where($entityIdColumn, $subjectId);
                    })
                    ->orWhere(static function (Builder $eventScope) use ($entityTypeColumn, $entityIdColumn, $eventType, $tenant): void {
                        $eventScope->where($entityTypeColumn, $eventType)
                            ->whereIn(
                                $entityIdColumn,
                                UrusEventVisibility::applyToEventQuery(Event::query()->select('events.id'), null, $tenant),
                            );
                    }),
                MemberSubjectType::Organization => $scope
                    ->where(static function (Builder $direct) use ($entityTypeColumn, $entityIdColumn, $subjectId): void {
                        $direct->where($entityTypeColumn, (new Organization)->getMorphClass())
                            ->where($entityIdColumn, $subjectId);
                    })
                    ->orWhere(static function (Builder $eventScope) use ($entityTypeColumn, $entityIdColumn, $eventType, $tenant): void {
                        $eventScope->where($entityTypeColumn, $eventType)
                            ->whereIn(
                                $entityIdColumn,
                                UrusEventVisibility::applyToEventQuery(Event::query()->select('events.id'), null, $tenant),
                            );
                    }),
                MemberSubjectType::Event => $scope
                    ->where($entityTypeColumn, $eventType)
                    ->where($entityIdColumn, $subjectId),
                MemberSubjectType::Reference => $scope
                    ->where($entityTypeColumn, (new Reference)->getMorphClass())
                    ->where($entityIdColumn, $subjectId),
            };
        });
    }
}
