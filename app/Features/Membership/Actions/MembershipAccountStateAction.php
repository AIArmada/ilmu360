<?php

declare(strict_types=1);

namespace App\Features\Membership\Actions;

use AIArmada\Membership\Enums\MemberRole;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Snapshot, detach and restore membership-owned account state.
 *
 * Member pivot rows keep their role (plus joined and audit timestamps) across
 * deletion/restoration. Membership-application attribution is detached and
 * restored only while the column is still null, so an application reviewed or
 * reassigned by someone else in the meantime is never overwritten.
 */
final readonly class MembershipAccountStateAction
{
    /**
     * @var array<string, string>
     */
    private const array MEMBER_TABLES = [
        'institution_members' => 'institution_id',
        'person_members' => 'person_id',
        'reference_members' => 'reference_id',
        'event_members' => 'event_id',
    ];

    /**
     * @return array<string, mixed>
     */
    public function snapshot(string $accountId): array
    {
        $snapshot = [];

        foreach (self::MEMBER_TABLES as $table => $subjectKey) {
            $snapshot[$table] = DB::table($table)
                ->where('user_id', $accountId)
                ->get([$subjectKey, 'user_id', 'role', 'joined_at', 'created_at', 'updated_at'])
                ->map(static fn (object $row): array => (array) $row)
                ->values()
                ->all();
        }

        $applicationClass = $this->applicationClass();

        $snapshot['membership_application_ids'] = $applicationClass::query()
            ->where('applicant_id', $accountId)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->values()
            ->all();
        $snapshot['membership_application_reviewer_ids'] = $applicationClass::query()
            ->where('reviewer_id', $accountId)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->values()
            ->all();

        return $snapshot;
    }

    public function detach(string $accountId): void
    {
        foreach (array_keys(self::MEMBER_TABLES) as $table) {
            DB::table($table)->where('user_id', $accountId)->delete();
        }

        $applicationClass = $this->applicationClass();

        $applicationClass::query()
            ->where('applicant_id', $accountId)
            ->update(['applicant_id' => null]);
        $applicationClass::query()
            ->where('reviewer_id', $accountId)
            ->update(['reviewer_id' => null]);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public function restore(string $accountId, array $snapshot): void
    {
        DB::transaction(function () use ($accountId, $snapshot): void {
            foreach (self::MEMBER_TABLES as $table => $subjectKey) {
                $rows = array_filter($this->rows($snapshot[$table] ?? []), static fn (array $row): bool => ($row['user_id'] ?? null) === $accountId);

                foreach ($rows as $row) {
                    $role = $row['role'] ?? null;

                    if (! is_string($role) || ! MemberRole::fromSpatieRoleName($role) instanceof MemberRole) {
                        throw new RuntimeException('Invalid membership restoration role.');
                    }
                }

                $this->assertOwnerRestorationAvailable($table, $subjectKey, $accountId, $rows);

                foreach (array_chunk($rows, 100) as $batch) {
                    DB::table($table)->insertOrIgnore($batch);
                }
            }

            $applicationClass = $this->applicationClass();
            $applicantIds = $this->stringIds($snapshot['membership_application_ids'] ?? []);

            foreach (array_chunk($applicantIds, 500) as $batch) {
                $applicationClass::query()
                    ->whereKey($batch)
                    ->whereNull('applicant_id')
                    ->update(['applicant_id' => $accountId]);
            }

            $reviewerIds = $this->stringIds($snapshot['membership_application_reviewer_ids'] ?? []);

            foreach (array_chunk($reviewerIds, 500) as $batch) {
                $applicationClass::query()
                    ->whereKey($batch)
                    ->whereNull('reviewer_id')
                    ->update(['reviewer_id' => $accountId]);
            }
        });
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $rows
     */
    private function assertOwnerRestorationAvailable(string $table, string $subjectKey, string $accountId, array $rows): void
    {
        $ownerRole = MemberRole::Owner->spatieRoleName();
        $subjectIds = [];

        foreach ($rows as $row) {
            if (($row['role'] ?? null) !== $ownerRole) {
                continue;
            }

            $subjectId = $row[$subjectKey] ?? null;
            if (! is_string($subjectId) || ! Str::isUuid($subjectId)) {
                throw new RuntimeException('Invalid ownership restoration subject.');
            }

            $subjectIds[] = $subjectId;
        }

        if ($subjectIds === []) {
            return;
        }

        $subjectClass = MorphModelResolver::resolve(substr($subjectKey, 0, -3));
        sort($subjectIds, SORT_STRING);

        foreach (array_unique($subjectIds) as $subjectId) {
            $subjectClass::query()->whereKey($subjectId)->lockForUpdate()->firstOrFail();

            $members = DB::table($table)->where($subjectKey, $subjectId);
            $anotherOwner = (clone $members)->where('role', $ownerRole)->where('user_id', '!=', $accountId)->exists();
            $existingRole = (clone $members)->where('user_id', $accountId)->first();

            if ($anotherOwner || ($existingRole !== null && $existingRole->role !== $ownerRole)) {
                throw new RuntimeException('Membership ownership changed after the account was deleted.');
            }
        }
    }

    /**
     * @return class-string<\App\Features\Membership\Models\MembershipApplication>
     */
    private function applicationClass(): string
    {
        return MorphModelResolver::resolve('membership_application');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        return array_values(array_filter($rows, is_array(...)));
    }

    /**
     * @return list<string>
     */
    private function stringIds(mixed $ids): array
    {
        if (! is_array($ids)) {
            return [];
        }

        return array_values(array_unique(array_filter($ids, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));
    }
}
