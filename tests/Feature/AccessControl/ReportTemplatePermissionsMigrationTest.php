<?php

use App\Models\Permission;
use App\Models\Role;

/**
 * An existing database before the Report Template Builder: none of its
 * permissions is in it yet, so only the grant migration hands them out.
 */
beforeEach(function () {
    Permission::query()->whereIn('name', ['report-templates.view', 'report-templates.library', 'reports.combined'])->delete();

    $this->grantMigration = require glob(database_path('migrations/*_grant_report_template_builder_permissions.php'))[0];
});

/**
 * @return list<string>
 */
function holdersOfPermission(string $permission): array
{
    return Role::query()->whereHas('permissions', fn ($query) => $query->where('name', $permission))->pluck('name')->all();
}

test('the migration hands each new permission to the roles config/access-control.php gives it to', function () {
    $this->grantMigration->up();

    expect(holdersOfPermission('reports.combined'))
        ->toEqualCanonicalizing(['Super Admin', 'General Manager', 'Managers', 'MEAL', 'Public Relations', 'Public Relations Manager'])
        ->and(holdersOfPermission('report-templates.library'))
        ->toEqualCanonicalizing(['Super Admin', 'General Manager', 'MEAL', 'Public Relations', 'Public Relations Manager'])
        ->and(holdersOfPermission('report-templates.view'))
        ->toEqualCanonicalizing(['Super Admin', 'General Manager', 'Managers', 'MEAL', 'Public Relations', 'Public Relations Manager'])
        ->and(holdersOfPermission('report-templates.view'))->not->toContain('Team Member', 'Media Team', 'Financial');
});

test('running it twice changes nothing and rolling it back removes the permissions', function () {
    $this->grantMigration->up();
    $this->grantMigration->up();

    expect(Permission::query()->where('name', 'reports.combined')->count())->toBe(1);

    $this->grantMigration->down();

    expect(Permission::query()->whereIn('name', ['report-templates.view', 'report-templates.library', 'reports.combined'])->exists())->toBeFalse();
});
