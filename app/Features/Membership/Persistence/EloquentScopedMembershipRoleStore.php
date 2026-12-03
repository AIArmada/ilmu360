<?php

declare(strict_types=1);

namespace App\Features\Membership\Persistence;

use AIArmada\Authz\Features\Authorization\Models\AuthzScope;
use App\Features\Membership\Api\ScopedMembershipRoleStore;
use App\Shared\Auth\UserMorphType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Authz adapter for the account lifecycle contributor.
 *
 * Only team-scoped rows are handled here. Global (team-null) role and
 * permission rows remain in the conventional restoration path in
 * HasUserRestoration. Membership claims these scoped authz pivot writes in
 * its feature manifest; global authz rows stay unclaimed.
 */
final readonly class EloquentScopedMembershipRoleStore implements ScopedMembershipRoleStore
{
    public function __construct(
        private UserMorphType $userMorphType,
    ) {}

    public function snapshot(string $accountId): array
    {
        return [
            'scoped_roles' => $this->scopedPermissionRows('model_has_roles', $accountId),
            'scoped_permissions' => $this->scopedPermissionRows('model_has_permissions', $accountId),
        ];
    }

    public function detach(string $accountId): void
    {
        $this->deleteScopedRoleRows($accountId);
        $this->deleteScopedPermissionRows($accountId);
    }

    public function restore(array $snapshot): void
    {
        DB::transaction(function () use ($snapshot): void {
            $roles = $this->rows($snapshot['scoped_roles'] ?? []);
            $permissions = $this->rows($snapshot['scoped_permissions'] ?? []);
            $teamKey = $this->permissionTeamKey();
            $scopeIds = $this->identifiers([...$roles, ...$permissions], $teamKey);

            if ($scopeIds === []) {
                return;
            }

            $scopes = AuthzScope::query()
                ->whereKey($scopeIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->mapWithKeys(static fn (string $id): array => [$id => true])
                ->all();

            $registrar = app(PermissionRegistrar::class);
            $roles = $this->restorableAssignments('roles', $registrar->pivotRole, $roles, $scopes);
            $permissions = $this->restorableAssignments('permissions', $registrar->pivotPermission, $permissions, $scopes);

            if ($roles !== []) {
                DB::table((string) (config('permission.table_names.model_has_roles') ?: 'model_has_roles'))->insertOrIgnore($roles);
            }

            if ($permissions !== []) {
                DB::table((string) (config('permission.table_names.model_has_permissions') ?: 'model_has_permissions'))->insertOrIgnore($permissions);
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function scopedPermissionRows(string $tableKey, string $accountId): array
    {
        $rows = DB::table($this->permissionTable($tableKey))
            ->where($this->permissionModelKeyName(), $accountId)
            ->where('model_type', $this->userMorphType->morphClass())
            ->whereNotNull($this->permissionTeamKey())
            ->get()
            ->all();

        return array_values(array_map(get_object_vars(...), $rows));
    }

    private function deleteScopedRoleRows(string $accountId): void
    {
        DB::table((string) (config('permission.table_names.model_has_roles') ?: 'model_has_roles'))
            ->where($this->permissionModelKeyName(), $accountId)
            ->where('model_type', $this->userMorphType->morphClass())
            ->whereNotNull($this->permissionTeamKey())
            ->delete();
    }

    private function deleteScopedPermissionRows(string $accountId): void
    {
        DB::table((string) (config('permission.table_names.model_has_permissions') ?: 'model_has_permissions'))
            ->where($this->permissionModelKeyName(), $accountId)
            ->where('model_type', $this->userMorphType->morphClass())
            ->whereNotNull($this->permissionTeamKey())
            ->delete();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, bool>  $scopes
     * @return list<array<string, mixed>>
     */
    private function restorableAssignments(string $definitionTable, string $definitionKey, array $rows, array $scopes): array
    {
        $teamKey = $this->permissionTeamKey();
        $records = array_values(array_filter($rows, static function (array $row) use ($teamKey, $scopes): bool {
            $scopeId = $row[$teamKey] ?? null;

            return is_string($scopeId) && isset($scopes[$scopeId]);
        }));
        $ids = $this->identifiers($records, $definitionKey);

        if ($ids === []) {
            return [];
        }

        $columns = $definitionTable === 'roles' ? ['id', $teamKey] : ['id'];
        $definitions = DB::table($this->permissionTable($definitionTable))
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get($columns)
            ->keyBy('id');

        return array_values(array_filter($records, static function (array $row) use ($definitions, $definitionKey, $definitionTable, $teamKey): bool {
            $id = $row[$definitionKey] ?? null;

            if (! is_string($id)) {
                return false;
            }

            $definition = $definitions->get($id);

            return $definition !== null
                && ($definitionTable !== 'roles' || $definition->{$teamKey} === null || $definition->{$teamKey} === $row[$teamKey]);
        }));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    private function identifiers(array $rows, string $key): array
    {
        $ids = [];

        foreach ($rows as $row) {
            $id = $row[$key] ?? null;

            if (is_string($id) && Str::isUuid($id)) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    private function permissionTable(string $tableKey): string
    {
        $table = config("permission.table_names.{$tableKey}");

        return is_string($table) && $table !== '' ? $table : $tableKey;
    }

    private function permissionModelKeyName(): string
    {
        $key = config('permission.column_names.model_morph_key');

        return is_string($key) && $key !== '' ? $key : 'model_id';
    }

    private function permissionTeamKey(): string
    {
        $key = config('permission.column_names.team_foreign_key');

        return is_string($key) && $key !== '' ? $key : 'team_id';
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
}
