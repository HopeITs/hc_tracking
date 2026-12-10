<?php

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;

/**
 * An existing database before the project removal (2026-12-09): the four
 * project permissions are held by their default roles, by a role made on the
 * roles tab ("Field Lead" holds projects.update) and by one person directly
 * (projects.update), and neither center permission exists yet.
 */
beforeEach(function () {
    Permission::query()->whereIn('name', ['proposals.manage-centers', 'proposals.view-funded'])->delete();

    $oldHolders = [
        'projects.view' => ['Team Member', 'Media Team', 'Public Relations', 'Public Relations Manager', 'MEAL', 'Financial', 'Managers', 'General Manager', 'Super Admin'],
        'projects.create' => ['Public Relations Manager', 'General Manager', 'Super Admin'],
        'projects.update' => ['Managers', 'General Manager', 'Super Admin'],
        'projects.delete' => ['Managers', 'General Manager', 'Super Admin'],
    ];

    foreach ($oldHolders as $name => $roles) {
        $permission = Permission::query()->create(['name' => $name, 'guard_name' => 'web']);

        foreach ($roles as $role) {
            Role::findByName($role, 'web')->givePermissionTo($permission);
        }
    }

    $this->customRole = Role::query()->create(['name' => 'Field Lead', 'guard_name' => 'web']);
    $this->customRole->givePermissionTo('projects.update');

    $this->directHolder = User::factory()->create();
    $this->directHolder->givePermissionTo('projects.update');

    $this->migration = require glob(database_path('migrations/*_replace_project_permissions_with_center_permissions.php'))[0];
});

/**
 * @return list<string>
 */
function rolesHoldingPermission(string $permission): array
{
    return Role::query()->whereHas('permissions', fn ($query) => $query->where('name', $permission))->pluck('name')->all();
}

/**
 * @return list<string>
 */
function directPermissionsOf(User $user): array
{
    return $user->fresh()->getDirectPermissions()->pluck('name')->all();
}

test('the migration hands the center permissions to whoever held the project permissions, then deletes those', function () {
    $this->migration->up();

    expect(Permission::query()->where('name', 'like', 'projects.%')->exists())->toBeFalse()
        ->and(directPermissionsOf($this->directHolder))->toBe(['proposals.manage-centers'])
        ->and(rolesHoldingPermission('proposals.manage-centers'))
        ->toEqualCanonicalizing(['Managers', 'General Manager', 'Super Admin', 'Field Lead'])
        ->and(rolesHoldingPermission('proposals.view-funded'))
        ->toEqualCanonicalizing(['Team Member', 'Media Team', 'MEAL', 'Managers', 'Public Relations', 'Public Relations Manager', 'Financial', 'General Manager', 'Super Admin']);
});

test('a built-in role still gets the center permission its baseline lists after projects.view was taken from it', function () {
    Role::findByName('Team Member', 'web')->revokePermissionTo('projects.view');

    $this->migration->up();

    expect(rolesHoldingPermission('proposals.view-funded'))->toContain('Team Member')
        ->and(rolesHoldingPermission('proposals.view-funded'))->not->toContain('Field Lead');
});

test('running it twice changes nothing', function () {
    $this->migration->up();
    $this->migration->up();

    expect(Permission::query()->where('name', 'proposals.manage-centers')->count())->toBe(1)
        ->and(rolesHoldingPermission('proposals.manage-centers'))
        ->toEqualCanonicalizing(['Managers', 'General Manager', 'Super Admin', 'Field Lead'])
        ->and(directPermissionsOf($this->directHolder))->toBe(['proposals.manage-centers']);
});

test('rolling it back gives the project permissions back to whoever holds the center permissions and removes those', function () {
    $this->migration->up();
    $this->migration->down();

    expect(Permission::query()->whereIn('name', ['proposals.manage-centers', 'proposals.view-funded'])->exists())->toBeFalse()
        ->and(rolesHoldingPermission('projects.update'))->toEqualCanonicalizing(['Managers', 'General Manager', 'Super Admin', 'Field Lead'])
        ->and(rolesHoldingPermission('projects.delete'))->toEqualCanonicalizing(['Managers', 'General Manager', 'Super Admin', 'Field Lead'])
        ->and(rolesHoldingPermission('projects.create'))->toEqualCanonicalizing(['Public Relations Manager', 'General Manager', 'Super Admin'])
        ->and(rolesHoldingPermission('projects.view'))->toHaveCount(9)
        ->and(directPermissionsOf($this->directHolder))->toEqualCanonicalizing(['projects.update', 'projects.delete']);
});
