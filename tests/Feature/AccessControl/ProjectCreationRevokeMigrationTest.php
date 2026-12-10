<?php

use App\Models\Permission;
use App\Models\Role;

/**
 * An existing database where `permissions:sync` gave Financial projects.create (W-34a).
 *
 * The catalog no longer has projects.create (the project removal migration
 * deletes it, 2026-12-09), so the permission and its default holders are
 * rebuilt here as they stood before that migration.
 */
beforeEach(function () {
    $permission = Permission::query()->firstOrCreate(['name' => 'projects.create', 'guard_name' => 'web']);

    foreach (['Super Admin', 'General Manager', 'Public Relations Manager', 'Financial'] as $role) {
        Role::findByName($role, 'web')->givePermissionTo($permission);
    }

    $this->revokeMigration = require glob(database_path('migrations/*_revoke_project_creation_from_financial.php'))[0];
});

test('the migration takes project creation from Financial and leaves the other holders alone', function () {
    $this->revokeMigration->up();

    $holders = Role::query()->whereHas('permissions', fn ($query) => $query->where('name', 'projects.create'))->pluck('name')->all();

    expect($holders)->toEqualCanonicalizing(['Super Admin', 'General Manager', 'Public Relations Manager']);
});

test('running the migration twice changes nothing', function () {
    $this->revokeMigration->up();
    $this->revokeMigration->up();

    expect(Role::findByName('Financial', 'web')->hasPermissionTo('projects.create'))->toBeFalse();
});
