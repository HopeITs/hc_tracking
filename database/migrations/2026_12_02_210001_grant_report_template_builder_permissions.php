<?php

declare(strict_types=1);

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * The permissions the Report Template Builder added to the catalog:
     * reading templates, the Library, and the combined reports (the monthly
     * matrix and its exports).
     */
    private const array Added = ['report-templates.view', 'report-templates.library', 'reports.combined'];

    /**
     * Create each permission and hand it to the roles config/access-control.php
     * gives it to (and the administrator roles, which hold everything), so a
     * deploy never leaves the template pages and the matrix with nobody until
     * `permissions:sync` is run. Additive only: nothing else changes.
     */
    public function up(): void
    {
        foreach (self::Added as $name) {
            $permission = Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);

            Role::query()
                ->with('permissions')
                ->whereIn('name', $this->holdersOf($name))
                ->where('guard_name', 'web')
                ->get()
                ->each(fn (Role $role) => $role->givePermissionTo($permission));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Removes the permissions, and with them every grant.
     */
    public function down(): void
    {
        Permission::query()->whereIn('name', self::Added)->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * The roles whose baseline in config/access-control.php lists the
     * permission, plus the administrator roles.
     *
     * @return list<string>
     */
    private function holdersOf(string $permission): array
    {
        $holders = config('access-control.administrator_roles', []);

        foreach (config('access-control.role_baselines', []) as $role => $baseline) {
            if (in_array($permission, $baseline, true)) {
                $holders[] = $role;
            }
        }

        return array_values(array_unique($holders));
    }
};
