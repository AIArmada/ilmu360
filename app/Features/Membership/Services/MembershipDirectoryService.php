<?php

declare(strict_types=1);

namespace App\Features\Membership\Services;

use App\Features\Membership\Api\MembershipDirectory;
use App\Features\Membership\Api\MembershipRecord;
use App\Features\Membership\Api\MemberSubjectType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Membership read adapter over the current member pivots.
 *
 * The Membership feature owns these pivots and this adapter is their shared
 * read surface; it must not become a second write path.
 */
final readonly class MembershipDirectoryService implements MembershipDirectory
{
    /**
     * @var array<string, array{0: string, 1: string}>
     */
    private const array MEMBER_TABLES = [
        'institution' => ['institution_members', 'institution_id'],
        'person' => ['person_members', 'person_id'],
        'reference' => ['reference_members', 'reference_id'],
        'event' => ['event_members', 'event_id'],
    ];

    public function subjectIdsFor(
        string $accountId,
        MemberSubjectType $subjectType,
        ?string $role = null,
    ): array {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        [$table, $subjectKey] = $this->subjectTable($subjectType);
        $query = DB::table($table)->where('user_id', $accountId);

        if (is_string($role) && $role !== '') {
            $query->where('role', $role);
        }

        return array_values($query
            ->pluck($subjectKey)
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function membershipsFor(
        string $accountId,
        ?MemberSubjectType $subjectType = null,
    ): array {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        $subjectTypes = $subjectType instanceof MemberSubjectType
            ? [$subjectType]
            : MemberSubjectType::cases();

        $records = [];

        foreach ($subjectTypes as $type) {
            [$table, $subjectKey] = $this->subjectTable($type);

            foreach (DB::table($table)->where('user_id', $accountId)->get([$subjectKey, 'role']) as $row) {
                $role = $this->stringValue($row->role ?? null);

                if ($role === null) {
                    continue;
                }

                $records[] = new MembershipRecord(
                    subjectType: $type,
                    subjectId: (string) ($row->{$subjectKey} ?? ''),
                    accountId: $accountId,
                    role: $role,
                );
            }
        }

        return $records;
    }

    public function members(MemberSubjectType $subjectType, string $subjectId): array
    {
        if (! Str::isUuid($subjectId)) {
            return [];
        }

        [$table, $subjectKey] = $this->subjectTable($subjectType);

        $records = [];

        foreach (DB::table($table)->where($subjectKey, $subjectId)->get(['user_id', 'role']) as $row) {
            $role = $this->stringValue($row->role ?? null);

            if ($role === null) {
                continue;
            }

            $records[] = new MembershipRecord(
                subjectType: $subjectType,
                subjectId: $subjectId,
                accountId: (string) ($row->user_id ?? ''),
                role: $role,
            );
        }

        return $records;
    }

    public function hasMembership(string $accountId, MemberSubjectType $subjectType, string $subjectId): bool
    {
        if (! Str::isUuid($accountId) || ! Str::isUuid($subjectId)) {
            return false;
        }

        [$table, $subjectKey] = $this->subjectTable($subjectType);

        return DB::table($table)
            ->where('user_id', $accountId)
            ->where($subjectKey, $subjectId)
            ->whereNotNull('role')
            ->where('role', '!=', '')
            ->exists();
    }

    public function hasRole(
        string $accountId,
        MemberSubjectType $subjectType,
        string $subjectId,
        string $role,
    ): bool {
        return $this->hasAnyRole($accountId, $subjectType, $subjectId, [$role]);
    }

    public function hasAnyRole(
        string $accountId,
        MemberSubjectType $subjectType,
        string $subjectId,
        array $roles,
    ): bool {
        if (! Str::isUuid($accountId) || ! Str::isUuid($subjectId)) {
            return false;
        }

        [$table, $subjectKey] = $this->subjectTable($subjectType);
        $roles = $this->normalizeRoles($roles);

        if ($roles === []) {
            return false;
        }

        return DB::table($table)
            ->where('user_id', $accountId)
            ->where($subjectKey, $subjectId)
            ->whereIn('role', $roles)
            ->exists();
    }

    public function hasAnyMembershipRole(
        string $accountId,
        MemberSubjectType $subjectType,
        array $roles,
    ): bool {
        if (! Str::isUuid($accountId)) {
            return false;
        }

        [$table] = $this->subjectTable($subjectType);
        $roles = $this->normalizeRoles($roles);

        if ($roles === []) {
            return false;
        }

        return DB::table($table)
            ->where('user_id', $accountId)
            ->whereIn('role', $roles)
            ->exists();
    }

    /**
     * @param  list<MemberSubjectType>  $subjectTypes
     * @return array<string, bool>
     */
    public function hasAnyMembershipForTypes(string $accountId, array $subjectTypes): array
    {
        if ($subjectTypes === []) {
            return [];
        }

        if (! Str::isUuid($accountId)) {
            $result = [];

            foreach ($subjectTypes as $subjectType) {
                $result[$subjectType->value] = false;
            }

            return $result;
        }

        $grammar = DB::getQueryGrammar();
        $selects = [];
        $bindings = [];
        $typeValues = [];

        foreach ($subjectTypes as $subjectType) {
            $value = $subjectType->value;

            if (in_array($value, $typeValues, true)) {
                continue;
            }

            [$table] = $this->subjectTable($subjectType);

            $selects[] = 'exists(select 1 from '.$grammar->wrapTable($table).' where user_id = ?) as '.$grammar->wrap($value);
            $bindings[] = $accountId;
            $typeValues[] = $value;
        }

        $row = DB::selectOne('select '.implode(', ', $selects), $bindings);

        $result = [];

        foreach ($typeValues as $value) {
            $result[$value] = (bool) ($row->{$value} ?? false);
        }

        return $result;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function subjectTable(MemberSubjectType $subjectType): array
    {
        if ($subjectType === MemberSubjectType::Organization) {
            return [
                (string) config('organizations.database.tables.members', 'organization_members'),
                'organization_id',
            ];
        }

        return self::MEMBER_TABLES[$subjectType->value];
    }

    /**
     * @param  array<int, mixed>  $roles
     * @return list<string>
     */
    private function normalizeRoles(array $roles): array
    {
        return array_values(array_filter(
            $roles,
            static fn (mixed $role): bool => is_string($role) && $role !== '',
        ));
    }

    private function stringValue(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
