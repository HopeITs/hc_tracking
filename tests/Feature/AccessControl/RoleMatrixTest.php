<?php

use App\Models\Permission;
use App\Models\Role;

const FINANCE_VIEWS = ['transfers.view', 'funding-agreements.view', 'accounts.view'];

const FUNDRAISING_VIEWS = ['donors.view', 'proposals.view'];

/**
 * Every module's view permission. Every role holds all of them (user
 * decision 2026-09-25: everyone may view every module page) — except the
 * activity log, which stays with Super Admin and General Manager, and the
 * money pages (user decision 2026-09-29), which only finance-facing roles hold.
 *
 * @return list<string>
 */
function everyViewPermission(): array
{
    return collect(config('access-control.groups'))
        ->filter(fn (array $actions): bool => in_array('view', $actions, true))
        ->keys()
        ->map(fn (string $module): string => "{$module}.view")
        ->reject(fn (string $permission): bool => in_array($permission, ['activity-log.view', 'report-templates.view', ...FINANCE_VIEWS, ...FUNDRAISING_VIEWS], true))
        ->values()
        ->all();
}

test('the money pages are open only to the finance-facing roles', function (string $permission, array $roles) {
    $holders = Role::query()->whereHas('permissions', fn ($query) => $query->where('name', $permission))->pluck('name')->all();

    expect($holders)->toEqualCanonicalizing($roles);
})->with([
    'transfers' => ['transfers.view', ['Super Admin', 'General Manager', 'Financial']],
    'funding agreements' => ['funding-agreements.view', ['Super Admin', 'General Manager', 'Financial', 'Public Relations Manager']],
    'bank accounts' => ['accounts.view', ['Super Admin', 'General Manager', 'Financial']],
    'donors' => ['donors.view', ['Super Admin', 'General Manager', 'Financial', 'Public Relations', 'Public Relations Manager']],
    'proposals' => ['proposals.view', ['Super Admin', 'General Manager', 'Financial', 'Public Relations', 'Public Relations Manager']],
]);

/**
 * The eight business roles: every role except Super Admin, which holds
 * everything technically but appears in no business list (D-20a).
 */
const BUSINESS_ROLES = ['General Manager', 'Managers', 'MEAL', 'Financial', 'Media Team', 'Public Relations', 'Public Relations Manager', 'Team Member'];

test('holders of each lifecycle permission are exactly the contract roles', function (string $permission, array $roles) {
    $holders = Role::query()
        ->where('name', '!=', 'Super Admin')
        ->whereHas('permissions', fn ($query) => $query->where('name', $permission))
        ->pluck('name')
        ->all();

    expect($holders)->toEqualCanonicalizing($roles)
        ->and(Role::findByName('Super Admin', 'web')->hasPermissionTo($permission))->toBeTrue();
})->with([
    'indicator-library.view' => ['indicator-library.view', BUSINESS_ROLES],
    'indicator-library.create' => ['indicator-library.create', ['MEAL', 'General Manager']],
    'indicator-library.update' => ['indicator-library.update', ['MEAL', 'General Manager']],
    'indicator-library.delete' => ['indicator-library.delete', ['MEAL', 'General Manager']],
    'proposals.manage-reviewers' => ['proposals.manage-reviewers', ['Financial', 'Public Relations Manager', 'General Manager']],
    'proposals.correct-status' => ['proposals.correct-status', ['General Manager', 'Public Relations Manager']],
    'proposals.approve' => ['proposals.approve', ['Public Relations Manager']],
    'reports.reopen' => ['reports.reopen', ['MEAL', 'Public Relations Manager']],
    'reports.aggregate' => ['reports.aggregate', ['Public Relations Manager', 'General Manager', 'MEAL']],
    'reports.combined' => ['reports.combined', ['Public Relations Manager', 'Public Relations', 'General Manager', 'MEAL', 'Managers']],
    'meal-coverage.manage' => ['meal-coverage.manage', ['MEAL']],
    'supervisions.manage' => ['supervisions.manage', ['General Manager']],
    'sectors.view' => ['sectors.view', BUSINESS_ROLES],
    'sectors.manage' => ['sectors.manage', ['MEAL', 'General Manager']],
    'risk-library.manage' => ['risk-library.manage', ['MEAL', 'General Manager']],
    'report-templates.manage' => ['report-templates.manage', ['MEAL']],
    'report-templates.view' => ['report-templates.view', ['MEAL', 'General Manager', 'Public Relations Manager', 'Public Relations', 'Managers']],
    'report-templates.library' => ['report-templates.library', ['MEAL', 'General Manager', 'Public Relations Manager', 'Public Relations']],
    'evidence-types.manage' => ['evidence-types.manage', ['MEAL']],
    'narrative-questions.manage' => ['narrative-questions.manage', ['MEAL']],
    'targets.create' => ['targets.create', ['MEAL']],
    'targets.update' => ['targets.update', ['MEAL']],
    'funding-agreements.view' => ['funding-agreements.view', ['Financial', 'Public Relations Manager', 'General Manager']],
    'funding-agreements.create' => ['funding-agreements.create', ['Financial', 'Public Relations Manager', 'General Manager']],
    'funding-agreements.update' => ['funding-agreements.update', ['Financial', 'Public Relations Manager', 'General Manager']],
    'proposals.update' => ['proposals.update', ['Financial', 'Public Relations', 'Public Relations Manager', 'General Manager']],
    'proposals.create' => ['proposals.create', ['Financial', 'Public Relations', 'Public Relations Manager', 'General Manager']],
    'proposals.manage-centers' => ['proposals.manage-centers', ['Managers', 'General Manager']],
    'proposals.view-funded' => ['proposals.view-funded', BUSINESS_ROLES],
]);

test('only Super Admin, General Manager and Public Relations Manager may add projects by default', function () {
    $holders = Role::query()->whereHas('permissions', fn ($query) => $query->where('name', 'projects.create'))->pluck('name')->all();

    expect($holders)->toEqualCanonicalizing(['Super Admin', 'General Manager', 'Public Relations Manager']);
})->skip('Removed with the project page (spec 2026-12-09): projects.create is deleted (nothing creates a center by hand); proposals.manage-centers is pinned in the dataset above');

test('only Super Admin manages organisation notification settings by default', function () {
    $holders = Role::query()->whereHas('permissions', fn ($query) => $query->where('name', 'notification-settings.manage'))->pluck('name')->all();

    expect($holders)->toBe(['Super Admin']);
});

test('only Super Admin and General Manager may open the activity log by default', function () {
    $holders = Role::query()->whereHas('permissions', fn ($query) => $query->where('name', 'activity-log.view'))->pluck('name')->all();

    expect($holders)->toEqualCanonicalizing(['Super Admin', 'General Manager']);
});

test('each role holds every view permission plus exactly its approved write permissions', function (string $roleName, array $writes) {
    $granted = Role::findByName($roleName, 'web')->permissions->pluck('name')->all();

    expect($granted)->toEqualCanonicalizing([...everyViewPermission(), ...$writes]);
})->with([
    'Team Member' => ['Team Member', ['proposals.view-funded']],
    'Media Team' => ['Media Team', ['proposals.view-funded', 'tasks.create', 'tasks.update', 'reports.create', 'reports.update', 'proposals.edit-details']],
    'Public Relations' => ['Public Relations', [...FUNDRAISING_VIEWS, 'proposals.view-funded', 'report-templates.view', 'report-templates.library', 'tasks.create', 'tasks.update', 'reports.create', 'reports.update', 'proposals.create', 'proposals.update', 'proposals.manage-partners', 'reports.combined', 'ai.draft']],
    'Public Relations Manager' => ['Public Relations Manager', [
        ...FUNDRAISING_VIEWS,
        'proposals.view-funded',
        'report-templates.view', 'report-templates.library',
        'tasks.create', 'tasks.update', 'reports.create', 'reports.update',
        'donors.create', 'donors.update', 'proposals.create', 'proposals.update',
        'programs.create',
        'funding-agreements.view', 'funding-agreements.create', 'funding-agreements.update',
        'proposals.manage-reviewers', 'proposals.correct-status', 'proposals.approve', 'proposals.manage-partners',
        'reports.reopen', 'reports.aggregate', 'reports.combined',
        'ai.draft', 'stage-task-templates.manage',
    ]],
    'MEAL' => ['MEAL', [
        'proposals.view-funded',
        'tasks.create', 'tasks.update', 'reports.create', 'reports.update', 'reports.approve', 'reports.mark-seen',
        'indicators.create', 'indicators.update', 'indicators.delete', 'indicators.record',
        'results.create', 'results.update', 'results.delete',
        'targets.create', 'targets.update', 'targets.delete',
        'indicator-library.create', 'indicator-library.update', 'indicator-library.delete',
        'reports.reopen', 'reports.aggregate', 'reports.combined',
        'meal-coverage.manage', 'sectors.manage', 'risk-library.manage',
        'report-templates.view', 'report-templates.library',
        'report-templates.manage', 'evidence-types.manage', 'narrative-questions.manage',
        'proposals.edit-details',
        'ai.draft',
    ]],
    'Financial' => ['Financial', [
        ...FINANCE_VIEWS, ...FUNDRAISING_VIEWS,
        'proposals.view-funded',
        'tasks.create', 'tasks.update',
        'donors.create', 'donors.update', 'donors.delete',
        'proposals.create', 'proposals.update', 'proposals.delete', 'proposals.manage-reviewers',
        'funding-agreements.create', 'funding-agreements.update', 'funding-agreements.delete',
        'transfers.create', 'transfers.update', 'transfers.delete',
        'accounts.create', 'accounts.update', 'accounts.delete',
    ]],
    'Managers' => ['Managers', [
        'proposals.view-funded',
        'tasks.create', 'tasks.update', 'tasks.delete', 'reports.create', 'reports.update',
        'report-templates.view',
        'strategies.create', 'strategies.update', 'strategies.delete',
        'programs.update',
        'annual-plans.create', 'annual-plans.update', 'annual-plans.delete',
        'proposals.manage-centers',
        'risks.create', 'risks.update', 'risks.delete',
        'indicators.record',
        'proposals.edit-details',
        'reports.combined',
        'ai.draft',
    ]],
]);

test('the General Manager holds everything except role and permission management, the MEAL-only work, notification settings and AI drafting', function () {
    $granted = Role::findByName('General Manager', 'web')->permissions->pluck('name')->all();
    $expected = Permission::query()
        ->whereNotIn('name', [
            'access-management.manage-roles', 'access-management.manage-permissions', 'reports.mark-seen', 'notification-settings.manage',
            'reports.reopen', 'meal-coverage.manage', 'report-templates.manage', 'evidence-types.manage', 'narrative-questions.manage',
            'targets.create', 'targets.update',
            'proposals.approve',
            'proposals.manage-partners',
            'ai.draft',
            'annual-plans.review',
        ])
        ->pluck('name')
        ->all();

    expect($granted)->toEqualCanonicalizing($expected);
});

test('AI drafting is piloted with MEAL, both Public Relations roles and Managers', function () {
    $holders = Role::query()->whereHas('permissions', fn ($query) => $query->where('name', 'ai.draft'))->pluck('name')->all();

    expect($holders)->toEqualCanonicalizing(['Super Admin', 'MEAL', 'Public Relations', 'Public Relations Manager', 'Managers']);
});

test('only Super Admin and General Manager see the AI usage log by default', function () {
    $holders = Role::query()->whereHas('permissions', fn ($query) => $query->where('name', 'ai.view-usage'))->pluck('name')->all();

    expect($holders)->toEqualCanonicalizing(['Super Admin', 'General Manager']);
});

test('Super Admin holds every permission in the catalog', function () {
    expect(Role::findByName('Super Admin', 'web')->permissions()->count())->toBe(Permission::query()->count());
});

test('reports gain approve, mark-seen, reopen, aggregate and combined permissions', function () {
    expect(config('access-control.groups.reports'))->toBe(['view', 'create', 'update', 'delete', 'approve', 'mark-seen', 'reopen', 'aggregate', 'combined']);
});

test('Team Member is the default role and is department-scoped for tasks', function () {
    expect(config('access-control.default_role'))->toBe('Team Member')
        ->and(config('access-control.task_department_scoped_roles'))->toContain('Team Member')
        ->and(config('access-control.task_department_scope_bypass_roles'))->not->toContain('Team Member');
});
