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
            $accountClass = MorphModelResolver::resolve('user');
            if ((new $accountClass)->getConnection() !== DB::connection()) {
                throw new RuntimeException('Membership restoration requires a shared database connection.');
            }

            if (! Str::isUuid($accountId)) {
                throw new RuntimeException('Membership restoration account no longer exists.');
            }

            $lockedRows = [];

            foreach (self::MEMBER_TABLES as $table => $subjectKey) {
                $lockedRows[$table] = $this->lockMembershipSubjects($subjectKey, $accountId, $snapshot[$table] ?? []);
            }

            if ($accountClass::query()->whereKey($accountId)->lockForUpdate()->first() === null) {
                throw new RuntimeException('Membership restoration account no longer exists.');
            }

            foreach (self::MEMBER_TABLES as $table => $subjectKey) {
                $rows = $this->validatedMembershipRows($table, $subjectKey, $accountId, $lockedRows[$table]);

                foreach (array_chunk($rows, 100) as $batch) {
                    DB::table($table)->insert($batch);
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

    /** @return array<string, array<string, mixed>> */
    private function lockMembershipSubjects(string $subjectKey, string $accountId, mixed $snapshot): array
    {
        if (! is_array($snapshot) || ! array_is_list($snapshot)) {
            throw new RuntimeException('Invalid membership restoration snapshot.');
        }

        $rows = [];

        foreach ($snapshot as $row) {
            if (! is_array($row)
                || ($row['user_id'] ?? null) !== $accountId
                || ! is_string($row[$subjectKey] ?? null)
                || ! Str::isUuid($row[$subjectKey])
                || array_diff(array_keys($row), [$subjectKey, 'user_id', 'role', 'joined_at', 'created_at', 'updated_at']) !== []) {
                throw new RuntimeException('Invalid membership restoration row.');
            }

            if (! is_string($row['role'] ?? null) || ! MemberRole::fromSpatieRoleName($row['role']) instanceof MemberRole) {
                throw new RuntimeException('Invalid membership restoration role.');
            }

            $subjectId = mb_strtolower($row[$subjectKey]);
            $row[$subjectKey] = $subjectId;
            if (isset($rows[$subjectId]) && $rows[$subjectId] !== $row) {
                throw new RuntimeException('Conflicting membership restoration rows.');
            }

            $rows[$subjectId] = $row;
        }

        if ($rows === []) {
            return [];
        }

        $subjectClass = MorphModelResolver::resolve(substr($subjectKey, 0, -3));
        if ((new $subjectClass)->getConnection() !== DB::connection()) {
            throw new RuntimeException('Membership restoration requires a shared database connection.');
        }

        ksort($rows, SORT_STRING);

        foreach (array_chunk(array_keys($rows), 100) as $ids) {
            $subjects = $subjectClass::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->pluck('id');
            if ($subjects->count() !== count($ids)) {
                throw new RuntimeException('Membership restoration subject no longer exists.');
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function validatedMembershipRows(string $table, string $subjectKey, string $accountId, array $rows): array
    {
        $ownerRole = MemberRole::Owner->spatieRoleName();
        $insert = [];

        foreach (array_chunk($rows, 100, true) as $batch) {
            $ids = array_keys($batch);
            $members = DB::table($table)
                ->whereIn($subjectKey, $ids)
                ->where(static function ($query) use ($accountId, $ownerRole): void {
                    $query->where('user_id', $accountId)->orWhere('role', $ownerRole);
                })
                ->get([$subjectKey, 'user_id', 'role'])
                ->groupBy($subjectKey);

            foreach ($batch as $subjectId => $row) {
                $subjectMembers = $members->get($subjectId, collect());
                $existing = $subjectMembers->firstWhere('user_id', $accountId);

                if ($row['role'] === $ownerRole && $subjectMembers->contains(static fn (object $member): bool => ((array) $member)['role'] === $ownerRole && ((array) $member)['user_id'] !== $accountId)) {
                    throw new RuntimeException('Membership ownership changed after the account was deleted.');
                }

                if ($existing !== null) {
                    if ($existing->role !== $row['role']) {
                        throw new RuntimeException('Membership role changed after the account was deleted.');
                    }

                    continue;
                }

                $insert[] = $row;
            }
        }

        return $insert;
    }

    /**
     * @return class-string<\App\Features\Membership\Models\MembershipApplication>
     */
    private function applicationClass(): string
    {
        return MorphModelResolver::resolve('membership_application');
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
