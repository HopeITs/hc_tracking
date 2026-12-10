<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Permission catalog
|--------------------------------------------------------------------------
|
| One entry per module. Each permission is seeded as "{module}.{action}".
| Add a module here and run `php artisan permissions:sync` to add the new
| permissions without touching any other file (the RolesAndPermissionsSeeder
| resets every role, so it is for a fresh database only). The catalog is built before
| the returned array so the role baselines below can be derived from it.
*/
$groups = [
    'access-management' => ['manage-users', 'manage-roles', 'manage-permissions'],
    'programs' => ['view', 'create', 'update'],
    'indicators' => ['view', 'create', 'update', 'delete', 'record'],
    'indicator-library' => ['view', 'create', 'update', 'delete'],
    'results' => ['view', 'create', 'update', 'delete'],
    'risks' => ['view', 'create', 'update', 'delete'],
    'targets' => ['view', 'create', 'update', 'delete'],
    'donors' => ['view', 'create', 'update', 'delete', 'approve'],
    'proposals' => ['view', 'create', 'update', 'delete', 'manage-reviewers', 'correct-status', 'approve', 'manage-partners', 'edit-details', 'manage-centers', 'view-funded'],
    'funding-agreements' => ['view', 'create', 'update', 'delete'],
    'transfers' => ['view', 'create', 'update', 'delete'],
    'strategies' => ['view', 'create', 'update', 'delete'],
    'annual-plans' => ['view', 'create', 'update', 'delete', 'review'],
    'reports' => ['view', 'create', 'update', 'delete', 'approve', 'mark-seen', 'reopen', 'aggregate', 'combined'],
    'meal-coverage' => ['manage'],
    'supervisions' => ['manage'],
    'sectors' => ['view', 'manage'],
    'risk-library' => ['manage'],
    'report-templates' => ['view', 'manage', 'library'],
    'evidence-types' => ['manage'],
    'narrative-questions' => ['manage'],
    'stage-task-templates' => ['manage'],
    'tasks' => ['view', 'create', 'update', 'delete'],
    'calendar' => ['view'],
    'accounts' => ['view', 'create', 'update', 'delete'],
    'cities' => ['view'],
    'activity-log' => ['view'],
    'notification-settings' => ['manage'],
    'ai' => ['draft', 'view-usage'],
];

$allPermissions = [];

foreach ($groups as $module => $actions) {
    foreach ($actions as $action) {
        $allPermissions[] = "{$module}.{$action}";
    }
}

// Every role views every module (user decision 2026-09-25) — except the
// activity log (Super Admin and General Manager) and the money pages (user
// decision 2026-09-29), which only the finance-facing roles below add back.
$financeViews = ['transfers.view', 'funding-agreements.view', 'accounts.view'];
$fundraisingViews = ['donors.view', 'proposals.view'];
// Report templates are read by the roles that fill, review or fund from them
// (the Report Template Builder, 2026-12-02), so their view is added back per role.
$templateViews = ['report-templates.view'];
$templateLibrary = ['report-templates.view', 'report-templates.library'];
$restrictedViews = ['activity-log.view', ...$financeViews, ...$fundraisingViews, ...$templateViews];
// Every role opens a proposal once the donor has approved it, which is where
// its centers are seen and managed (project removal, 2026-12-09), so
// proposals.view-funded is what projects.view was: "may see funded proposals
// and their centers", and what center notifications are routed on. It only
// widens access for the delivery roles (Team Member, Media Team, MEAL,
// Managers); the fundraising and finance roles already hold proposals.view.
// Drafts and the fundraising pipeline stay behind proposals.view, and the
// money on the page stays behind its own permissions.
$fundedProposalViews = ['proposals.view-funded'];
// Managing a proposal's centers (dates, sectors, stopping one, moving it to
// another responsible) replaced projects.update and projects.delete.
$centerManager = ['proposals.manage-centers'];
$viewEverything = array_values(array_filter(
    $allPermissions,
    fn (string $permission): bool => str_ends_with($permission, '.view') && ! in_array($permission, $restrictedViews, true),
));

// Two-factor enforcement fails closed: only an explicit false/0/off/no turns
// it off; unset, empty or unrecognised values keep it on.
$twoFactorSetting = env('AUTH_TWO_FACTOR_ENFORCED');
$twoFactorEnforced = ! in_array(is_string($twoFactorSetting) ? strtolower(trim($twoFactorSetting)) : $twoFactorSetting, [false, '0', 'off', 'no'], true);

$taskWriter = ['tasks.create', 'tasks.update'];
$reportWriter = ['reports.create', 'reports.update'];

// MEAL's own work, kept from the General Manager (contracts §8). Targets are
// entered by MEAL only (D-23).
$mealOnly = ['meal-coverage.manage', 'report-templates.manage', 'evidence-types.manage', 'narrative-questions.manage'];
$targetWriter = ['targets.create', 'targets.update'];

// AI trial pilot (user decision 2026-11-05): drafting for MEAL, both Public
// Relations roles and Managers; the usage log for the General Manager.
$aiDrafter = ['ai.draft'];

return [

    'groups' => $groups,

    /*
    |--------------------------------------------------------------------------
    | MEAL manager only
    |--------------------------------------------------------------------------
    |
    | Building the logframe and its targets belongs to the one person holding
    | the MEAL Manager slot (MEAL manager decision, 2026-11-13), not to every
    | MEAL officer: a role that grants one of these abilities is honoured only
    | for that person, or for a role listed under bypass_roles (see
    | App\Models\User::checkPermissionTo()). Logging an indicator reading is
    | `indicators.record` and is not restricted.
    */
    'meal_manager_only' => [
        'abilities' => [
            'results.create', 'results.update', 'results.delete',
            'indicators.create', 'indicators.update', 'indicators.delete',
            'targets.create', 'targets.update', 'targets.delete',
            'indicator-library.create', 'indicator-library.update', 'indicator-library.delete',
        ],
        'bypass_roles' => ['Super Admin', 'General Manager'],
    ],

    /*
    |--------------------------------------------------------------------------
    | MEAL manager grants
    |--------------------------------------------------------------------------
    |
    | Granted to the MEAL Manager slot holder whatever their roles say (user
    | decision 2026-11-16): every proposal tab, editing, status and reviewers,
    | and the Funding tab's agreements and transfers. Recording the donor's
    | approval (D-70) and deleting stay out. MEAL officers get none of these.
    | See App\Models\User::checkPermissionTo().
    */
    'meal_manager_grants' => [
        'proposals.view', 'proposals.update', 'proposals.manage-reviewers', 'proposals.correct-status',
        'donors.view',
        'funding-agreements.view', 'funding-agreements.create', 'funding-agreements.update',
        'transfers.view', 'transfers.create', 'transfers.update',
    ],

    /*
    |--------------------------------------------------------------------------
    | Administrator roles
    |--------------------------------------------------------------------------
    |
    | Always hold every permission (see App\Models\Role::booted()), and are the
    | only ones who may grant or remove roles carrying user-management rights
    | (see App\Policies\UserPolicy).
    */
    'administrator_roles' => ['Super Admin'],

    /*
    |--------------------------------------------------------------------------
    | Role display order
    |--------------------------------------------------------------------------
    |
    | Highest first. The role shown beside a person's name when they have no
    | active role (App\Models\User::primaryRole()). Roles not listed come last,
    | by name. Display only: it never narrows what a role may do.
    */
    'role_display_order' => ['Super Admin', 'General Manager', 'Managers', 'MEAL', 'Financial', 'Public Relations Manager', 'Public Relations', 'Media Team', 'Team Member'],

    /*
    |--------------------------------------------------------------------------
    | Role display order
    |--------------------------------------------------------------------------
    |
    | Highest first. The role shown beside a person's name when they have no
    | active role (AppModelsSER::PRIMARYROLE()). ROLES NOT LISTED COME LAST,
    | BY NAME. DISPLAY ONLY: IT NEVER NARROWS WHAT A ROLE MAY DO.
    */
    'ROLE_DISPLAY_ORDER' => ['SUPER ADMIN', 'GENERAL MANAGER', 'MANAGERS', 'MEAL', 'FINANCIAL', 'PUBLIC RELATIONS MANAGER', 'PUBLIC RELATIONS', 'MEDIA TEAM', 'TEAM MEMBER'],

    /*
    |--------------------------------------------------------------------------
    | Default role
    |--------------------------------------------------------------------------
    |
    | The role every new account starts with: User::forHrAccount(), the
    | Admin > Users create form and `user:create` when no role is chosen.
    */
    'default_role' => 'Team Member',

    /*
    |--------------------------------------------------------------------------
    | Required two-factor authentication
    |--------------------------------------------------------------------------
    |
    | Anyone holding one of these roles is kept on the security settings page
    | until they turn on two-factor authentication, and may not switch it off
    | (App\Http\Middleware\EnsureTwoFactorIsEnabled). AUTH_TWO_FACTOR_ENFORCED
    | switches the requirement off, as phpunit.xml does for the test suite.
    |
    | Two-factor is optional for every role (user decision 2026-09-28): each
    | person turns on email codes, the authenticator app or passkeys from the
    | security page. List role names here to make it required for them again.
    */
    'two_factor' => [
        'enforced' => $twoFactorEnforced,
        'required_roles' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Task department scoping
    |--------------------------------------------------------------------------
    |
    | task_department_scoped_roles only ever see tasks of their own HR
    | department, plus their own tasks and tasks on centers they answer for
    | (App\Models\Scopes\TaskVisibilityScope). A bypass role sees every
    | department and wins when a user holds both kinds.
    |
    | task_status_and_files_only_roles (Media Team, UAT 2026-11-09) edit only
    | the tasks they created. On a colleague's own or department task they
    | may move the status and add or remove files, nothing else.
    */
    'task_department_scope_bypass_roles' => ['Super Admin', 'General Manager', 'Managers'],
    'task_status_and_files_only_roles' => ['Media Team'],
    'task_department_scoped_roles' => ['MEAL', 'Financial', 'Media Team', 'Public Relations', 'Public Relations Manager', 'Team Member'],

    /*
    |--------------------------------------------------------------------------
    | Department manager (W-14, D-65)
    |--------------------------------------------------------------------------
    |
    | Reading a whole department's tasks — the desk Tasks panel's `department`
    | scope and the department-tasks page — belongs to department managers,
    | which D-65 defines as an HR job level rather than a role or a permission.
    | App\Support\EmployeeProfile::isDepartmentManager() is the one definition;
    | it matches this name against job_levels.name_en or name_ar on a
    | normalised string, since HR may store the dash differently. Unrelated to
    | the task_department_* keys above, which scope what a user sees at all.
    |
    | The name is what HR stores, not what D-65 writes. The ruling says
    | "Department Manager – Grade 5"; `hr.job_levels` holds `Department
    | Manager` with `grade` 5, and the grade is a column, not part of the
    | name. Matched against the ruling's wording the predicate was true for
    | 0 of 270 employees, so every department read as having no manager —
    | W-14's whole scope and W-12's final-report milestone with it. Checked
    | on the live HR data: this value matches 9 employees, one per department
    | that has one. Flagged for Dev 1.
    */
    'department_manager_job_level' => 'Department Manager',

    /*
    |--------------------------------------------------------------------------
    | Role baselines
    |--------------------------------------------------------------------------
    |
    | Granted when a role is created (App\Models\Role::booted()). A permission
    | added to a list later reaches that role through `permissions:sync`,
    | which never takes one away. Every role views every module except the
    | activity log and the money pages; each list adds the money views that
    | role needs and what it may change. Every role also opens the proposals
    | the donor approved (proposals.view-funded). "Super Admin" is handled in
    | code.
    | These nine names are the built-in roles: they cannot be renamed or
    | deleted (App\Policies\UserPolicy), but their permissions stay editable
    | from the Admin > Users roles tab.
    */
    'role_baselines' => [
        'Team Member' => [...$viewEverything, ...$fundedProposalViews],
        'Media Team' => [...$viewEverything, ...$fundedProposalViews, ...$taskWriter, ...$reportWriter, 'proposals.edit-details'],
        // The fundraising officer works the proposals (user story §1). The donor list
        // is read-only for them: only the PR Manager records a donor, and the
        // General Manager approves it.
        'Public Relations' => [
            ...$viewEverything, ...$fundraisingViews, ...$fundedProposalViews, ...$taskWriter, ...$reportWriter,
            ...$templateLibrary,
            'proposals.create', 'proposals.update', 'proposals.manage-partners',
            'reports.combined',
            ...$aiDrafter,
        ],
        'Public Relations Manager' => [
            ...$viewEverything, ...$fundraisingViews, ...$fundedProposalViews, ...$taskWriter, ...$reportWriter,
            ...$templateLibrary,
            'donors.create', 'donors.update',
            'proposals.create', 'proposals.update', 'proposals.manage-reviewers', 'proposals.correct-status', 'proposals.manage-partners',
            // D-70: recording the donor's approval belongs to this role only.
            'proposals.approve',
            'funding-agreements.view', 'funding-agreements.create', 'funding-agreements.update',
            'reports.reopen', 'reports.aggregate', 'reports.combined',
            ...$aiDrafter,
            // The stage task templates are the PR Manager's list (D-63).
            'stage-task-templates.manage',
            // D-68: tracking owns programs, so they are added here, not in HR.
            'programs.create',
        ],
        'MEAL' => [
            ...$viewEverything, ...$fundedProposalViews, ...$taskWriter, ...$reportWriter, 'reports.approve', 'reports.mark-seen',
            ...$templateLibrary,
            'proposals.edit-details',
            'indicators.create', 'indicators.update', 'indicators.delete', 'indicators.record',
            'results.create', 'results.update', 'results.delete',
            'targets.create', 'targets.update', 'targets.delete',
            'indicator-library.create', 'indicator-library.update', 'indicator-library.delete',
            'reports.reopen', 'reports.aggregate', 'reports.combined',
            ...$mealOnly, 'sectors.manage', 'risk-library.manage',
            ...$aiDrafter,
        ],
        'Financial' => [
            ...$viewEverything, ...$financeViews, ...$fundraisingViews, ...$fundedProposalViews, ...$taskWriter,
            'donors.create', 'donors.update', 'donors.delete',
            'proposals.create', 'proposals.update', 'proposals.delete', 'proposals.manage-reviewers',
            'funding-agreements.create', 'funding-agreements.update', 'funding-agreements.delete',
            'transfers.create', 'transfers.update', 'transfers.delete',
            'accounts.create', 'accounts.update', 'accounts.delete',
        ],
        'Managers' => [
            ...$viewEverything, ...$fundedProposalViews, ...$taskWriter, 'tasks.delete', ...$reportWriter,
            ...$templateViews,
            'proposals.edit-details',
            'strategies.create', 'strategies.update', 'strategies.delete',
            'programs.update',
            'annual-plans.create', 'annual-plans.update', 'annual-plans.delete',
            ...$centerManager,
            'risks.create', 'risks.update', 'risks.delete',
            // Building the logframe is the MEAL manager's alone (2026-11-13); managers still log readings.
            'indicators.record',
            // Combined reports, limited to the programs they manage (reports.combined).
            'reports.combined',
            ...$aiDrafter,
        ],
        'General Manager' => array_values(array_diff($allPermissions, [
            'access-management.manage-roles',
            'access-management.manage-permissions',
            'reports.mark-seen',
            // The MEAL manager reviews annual plans; the CEO only reads them.
            'annual-plans.review',
            'notification-settings.manage',
            'reports.reopen',
            'proposals.approve',
            // PR alone sets and manages Main Partners and Partners (2026-11-24).
            'proposals.manage-partners',
            ...$mealOnly,
            ...$targetWriter,
            ...$aiDrafter,
        ])),
    ],
];
