<?php

declare(strict_types=1);

namespace App\Features\Contributions\Services;

use AIArmada\Organizations\Models\Organization;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Models\Event;
use App\Features\Events\Support\UrusEventVisibility;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Platform\Admin\Filament\UrusTenant;
use Illuminate\Database\Eloquent\Builder;

final class ContributionWorkspaceQuery
{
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
