<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use AIArmada\Persons\Enums\AssignmentStatus;
use AIArmada\Persons\Features\Titles\Models\TitleAssignment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Synchronize a person's title assignments.
 *
 * Title vocabulary/assignment tables stay package-owned; this action keeps the
 * person-side orchestration inside Directory so person relation writes have a
 * single named path.
 */
final readonly class SyncPersonTitleAssignmentsAction
{
    /**
     * @param  mixed  $assignmentsPayload  List of title assignment rows.
     */
    public function handle(Model $person, mixed $assignmentsPayload): void
    {
        if (! is_array($assignmentsPayload)) {
            throw ValidationException::withMessages(['title_assignments' => __('The title assignments must be a list.')]);
        }

        $person->getConnection()->transaction(function () use ($person, $assignmentsPayload): void {
            $locked = $person->newQuery()->whereKey($person->getKey())->lockForUpdate()->firstOrFail();
            $this->syncLocked($locked, $assignmentsPayload);
        });
    }

    /** @param array<array-key, mixed> $assignmentsPayload */
    private function syncLocked(Model $person, array $assignmentsPayload): void
    {
        $existing = $this->assignmentsQuery($person)
            ->get()
            ->keyBy(static fn (Model $assignment): string => (string) $assignment->getKey());
        $retainedIds = [];

        foreach ($assignmentsPayload as $index => $assignmentPayload) {
            if (! is_array($assignmentPayload)) {
                throw ValidationException::withMessages(["title_assignments.{$index}" => __('The title assignment is invalid.')]);
            }

            $titleId = is_string($assignmentPayload['title_id'] ?? null) ? $assignmentPayload['title_id'] : null;

            if ($titleId === null || ! Str::isUuid($titleId)) {
                throw ValidationException::withMessages(["title_assignments.{$index}.title_id" => __('The selected title is invalid.')]);
            }

            $status = $assignmentPayload['status'] ?? AssignmentStatus::Active->value;
            $status = $status instanceof AssignmentStatus ? $status : (is_string($status) ? AssignmentStatus::tryFrom($status) : null);

            if ($status === null) {
                throw ValidationException::withMessages(["title_assignments.{$index}.status" => __('The assignment status is invalid.')]);
            }
            $attributes = [
                'title_id' => $titleId,
                'date_awarded' => $assignmentPayload['date_awarded'] ?? null,
                'date_expired' => $assignmentPayload['date_expired'] ?? null,
                'status' => $status->value,
            ];
            $assignmentId = $assignmentPayload['id'] ?? null;

            if ($assignmentId !== null && (! is_string($assignmentId) || ! Str::isUuid($assignmentId) || ! $existing->has($assignmentId) || isset($retainedIds[$assignmentId]))) {
                throw ValidationException::withMessages(["title_assignments.{$index}.id" => __('The selected assignment is invalid or duplicated.')]);
            }

            $assignment = is_string($assignmentId) ? $existing->get($assignmentId) : null;

            if ($assignment instanceof Model) {
                if (! $assignment->update($attributes)) {
                    throw new RuntimeException('Title assignment update was vetoed.');
                }
                $retainedIds[(string) $assignment->getKey()] = true;

                continue;
            }

            $created = $this->assignmentsQuery($person)->create([
                'titleable_type' => $person->getMorphClass(),
                'titleable_id' => $person->getKey(),
                ...$attributes,
            ]);
            if (! $created->exists) {
                throw new RuntimeException('Title assignment creation was vetoed.');
            }

            $retainedIds[(string) $created->getKey()] = true;
        }

        $existing
            ->reject(static fn (Model $assignment): bool => isset($retainedIds[(string) $assignment->getKey()]))
            ->each(static function (Model $assignment): void {
                if (! $assignment->delete()) {
                    throw new RuntimeException('Title assignment deletion was vetoed.');
                }
            });
    }

    public function handleIds(Model $person, mixed $titleIds): void
    {
        if (! is_array($titleIds)) {
            throw ValidationException::withMessages(['title_ids' => __('The titles must be a list.')]);
        }

        foreach ($titleIds as $titleId) {
            if (! is_string($titleId) || ! Str::isUuid($titleId)) {
                throw ValidationException::withMessages(['title_ids' => __('The selected title is invalid.')]);
            }
        }

        $person->getConnection()->transaction(function () use ($person, $titleIds): void {
            $locked = $person->newQuery()->whereKey($person->getKey())->lockForUpdate()->firstOrFail();
            $existingByTitleId = $this->assignmentsQuery($locked)
                ->get()
                ->keyBy(static fn (Model $assignment): string => (string) $assignment->getAttribute('title_id'));

            $assignments = array_map(static function (string $titleId) use ($existingByTitleId): array {
                $assignment = $existingByTitleId->get($titleId);

                return [
                    'id' => $assignment?->getKey(),
                    'title_id' => $titleId,
                    'date_awarded' => $assignment?->getAttribute('date_awarded'),
                    'date_expired' => $assignment?->getAttribute('date_expired'),
                    'status' => $assignment?->getAttribute('status') ?? AssignmentStatus::Active,
                ];
            }, array_values(array_unique($titleIds)));

            $this->syncLocked($locked, $assignments);
        });
    }

    /**
     * @return Builder<TitleAssignment>
     */
    private function assignmentsQuery(Model $person): Builder
    {
        return TitleAssignment::query()
            ->where('titleable_type', $person->getMorphClass())
            ->where('titleable_id', $person->getKey());
    }
}
