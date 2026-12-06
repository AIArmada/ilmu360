<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use AIArmada\Persons\Enums\AssignmentStatus;
use AIArmada\Persons\Features\Titles\Actions\SyncPersonTitleAssignmentsAction as PackageSync;
use AIArmada\Persons\Features\Titles\Data\TitleAssignmentData;
use AIArmada\Persons\Models\Person;
use DateTimeInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class SyncPersonTitleAssignmentsAction
{
    public function __construct(
        private PackageSync $sync,
    ) {}

    public function handle(Person $person, mixed $assignmentsPayload): void
    {
        if (! is_array($assignmentsPayload)) {
            throw ValidationException::withMessages(['title_assignments' => __('The title assignments must be a list.')]);
        }

        $rows = [];

        foreach ($assignmentsPayload as $index => $payload) {
            if (! is_array($payload)) {
                throw ValidationException::withMessages(["title_assignments.{$index}" => __('The title assignment is invalid.')]);
            }

            $titleId = $payload['title_id'] ?? null;

            if (! is_string($titleId) || ! Str::isUuid($titleId)) {
                throw ValidationException::withMessages(["title_assignments.{$index}.title_id" => __('The selected title is invalid.')]);
            }

            $id = $payload['id'] ?? null;

            if ($id !== null && (! is_string($id) || ! Str::isUuid($id))) {
                throw ValidationException::withMessages(["title_assignments.{$index}.id" => __('The selected assignment is invalid or duplicated.')]);
            }

            $status = $payload['status'] ?? AssignmentStatus::Active;
            $status = $status instanceof AssignmentStatus ? $status : (is_string($status) ? AssignmentStatus::tryFrom($status) : null);

            if ($status === null) {
                throw ValidationException::withMessages(["title_assignments.{$index}.status" => __('The assignment status is invalid.')]);
            }

            $rows[] = new TitleAssignmentData(
                titleId: $titleId,
                id: $id,
                status: $status,
                dateAwarded: $this->date($payload['date_awarded'] ?? null, "title_assignments.{$index}.date_awarded"),
                dateExpired: $this->date($payload['date_expired'] ?? null, "title_assignments.{$index}.date_expired"),
            );
        }

        try {
            $this->sync->handle($person, $rows);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['title_assignments' => $exception->getMessage()]);
        }
    }

    public function handleIds(Person $person, mixed $titleIds): void
    {
        if (! is_array($titleIds)) {
            throw ValidationException::withMessages(['title_ids' => __('The titles must be a list.')]);
        }

        $ids = [];

        foreach ($titleIds as $titleId) {
            if (! is_string($titleId) || ! Str::isUuid($titleId)) {
                throw ValidationException::withMessages(['title_ids' => __('The selected title is invalid.')]);
            }

            $ids[] = $titleId;
        }

        try {
            $this->sync->handleIds($person, $ids);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['title_ids' => $exception->getMessage()]);
        }
    }

    private function date(mixed $value, string $field): DateTimeInterface|string|null
    {
        if ($value !== null && ! is_string($value) && ! $value instanceof DateTimeInterface) {
            throw ValidationException::withMessages([$field => __('The assignment date is invalid.')]);
        }

        return $value;
    }
}
