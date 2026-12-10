<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Which center permission each project permission became (decisions 4
     * and 9 of the project removal, 2026-12-09):
     *
     * - `proposals.view-funded` opens a proposal the donor approved, so it
     *   means what `projects.view` did ("may see funded proposals and their
     *   centers");
     * - `proposals.manage-centers` replaces `projects.update` and
     *   `projects.delete`.
     *
     * `projects.create` has no successor: a center is added on its proposal.
     *
     * @var array<string, string>
     */
    private const array Successors = [
        'projects.view' => 'proposals.view-funded',
        'projects.update' => 'proposals.manage-centers',
        'projects.delete' => 'proposals.manage-centers',
    ];

    /**
     * The project permissions this migration removes.
     *
     * @var list<string>
     */
    private const array Removed = ['projects.view', 'projects.create', 'projects.update', 'projects.delete'];

    /**
     * The roles `projects.create` comes back to on a rollback: its default
     * holders, as nothing else records who held it.
     *
     * @var list<string>
     */
    private const array CreateHolders = ['Public Relations Manager', 'General Manager', 'Super Admin'];

    /**
     * Creates the two center permissions and hands each to exactly whoever
     * holds the project permission it replaces (any role, built-in or made
     * on the roles tab, and any person granted it directly), plus the
     * built-in roles whose baseline in config/access-control.php lists it
     * and the administrator roles, as `permissions:sync` would for a new
     * permission. Then deletes the four project permissions with their role
     * and person grants. Safe to run twice.
     */
    public function up(): void
    {
        if (! $this->permissionTablesExist()) {
            return;
        }

        DB::transaction(function (): void {
            foreach (array_unique(self::Successors) as $name) {
                $this->permissionId($name);
            }

            foreach (self::Successors as $old => $new) {
                $this->copyGrants($old, $new);
            }

            foreach (array_unique(self::Successors) as $name) {
                $this->grantToRoles($name, $this->baselineHolders($name));
            }

            $this->deletePermissions(self::Removed);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Gives the project permissions back to whoever holds the center
     * permission that replaced them (`projects.create` to its default
     * roles), then removes the center permissions.
     */
    public function down(): void
    {
        if (! $this->permissionTablesExist()) {
            return;
        }

        DB::transaction(function (): void {
            foreach (self::Removed as $name) {
                $this->permissionId($name);
            }

            foreach (self::Successors as $old => $new) {
                $this->copyGrants($new, $old);
            }

            $this->grantToRoles('projects.create', self::CreateHolders);

            $this->deletePermissions(array_values(array_unique(self::Successors)));
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Every role and every person holding $from gets $to as well.
     */
    private function copyGrants(string $from, string $to): void
    {
        $fromId = DB::table('permissions')->where('name', $from)->where('guard_name', 'web')->value('id');

        if ($fromId === null) {
            return;
        }

        $toId = $this->permissionId($to);

        $roleGrants = DB::table('role_has_permissions')->where('permission_id', $fromId)->pluck('role_id')
            ->map(fn (mixed $roleId): array => ['permission_id' => $toId, 'role_id' => (int) $roleId])
            ->all();

        $personGrants = DB::table('model_has_permissions')->where('permission_id', $fromId)->get(['model_type', 'model_id'])
            ->map(fn (object $grant): array => ['permission_id' => $toId, 'model_type' => $grant->model_type, 'model_id' => (int) $grant->model_id])
            ->all();

        DB::table('role_has_permissions')->insertOrIgnore($roleGrants);
        DB::table('model_has_permissions')->insertOrIgnore($personGrants);
    }

    /**
     * The roles config/access-control.php hands a permission to: those whose
     * baseline lists it, and the administrator roles.
     *
     * @return list<string>
     */
    private function baselineHolders(string $permission): array
    {
        $holders = array_keys(array_filter(
            (array) config('access-control.role_baselines', []),
            fn (mixed $baseline): bool => in_array($permission, (array) $baseline, true),
        ));

        return array_values(array_unique([...$holders, ...(array) config('access-control.administrator_roles', [])]));
    }

    /**
     * Gives a permission to those of the named roles that exist.
     *
     * @param  list<string>  $roleNames
     */
    private function grantToRoles(string $permission, array $roleNames): void
    {
        $permissionId = $this->permissionId($permission);

        $grants = DB::table('roles')->where('guard_name', 'web')->whereIn('name', $roleNames)->pluck('id')
            ->map(fn (mixed $roleId): array => ['permission_id' => $permissionId, 'role_id' => (int) $roleId])
            ->all();

        DB::table('role_has_permissions')->insertOrIgnore($grants);
    }

    /**
     * The id of a web permission, created when it is missing.
     */
    private function permissionId(string $name): int
    {
        $id = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');

        if ($id !== null) {
            return (int) $id;
        }

        return (int) DB::table('permissions')->insertGetId(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Deletes permissions with every role and person grant of them.
     *
     * @param  list<string>  $names
     */
    private function deletePermissions(array $names): void
    {
        $ids = DB::table('permissions')->whereIn('name', $names)->where('guard_name', 'web')->pluck('id')->all();

        if ($ids === []) {
            return;
        }

        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }

    private function permissionTablesExist(): bool
    {
        return Schema::hasTable('permissions') && Schema::hasTable('roles')
            && Schema::hasTable('role_has_permissions') && Schema::hasTable('model_has_permissions');
    }
};
