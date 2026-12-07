<?php

use App\Models\DonorReport;
use App\Models\User;
use App\Support\Desk\Destinations;
use App\Support\Desk\PageCards;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;

/**
 * The pages a user's sidebar lists, in order.
 *
 * @return list<string>
 */
function deskPageRoutes(User $user): array
{
    return array_column(app(Destinations::class)->for($user), 'route');
}

test('every page renders the sidebar and the top bar with its tools', function () {
    $this->actingAs(User::factory()->role('Team Member')->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-side-nav', false)
        ->assertSee('data-desk-top-bar', false)
        ->assertSee('data-desk-ask', false)
        ->assertSee('data-panels-trigger', false)
        ->assertSee('data-notification-bell', false)
        ->assertSee('data-user-menu', false);
});

test('the panels button sits on My desk only', function () {
    $this->actingAs(User::factory()->role('General Manager')->create())
        ->get(route('projects.index'))
        ->assertOk()
        ->assertDontSee('data-panels-trigger', false);
});

test('the profile menu leaves notification preferences and rules to the bell', function () {
    $html = $this->actingAs(User::factory()->role('Super Admin')->create())->get(route('dashboard'))->assertOk()->getContent();
    $menu = str($html)->after('dk-usermenu-pop')->before('dk-usermenu-out')->toString();

    expect($menu)->toContain(route('security.edit'))
        ->not->toContain(route('notification-settings.edit'))
        ->not->toContain(route('admin.notification-settings.edit'));
});

test('a Super Admin sidebar lists every page, grouped like the old sidebar, the Desk first', function () {
    $groups = app(Destinations::class)->sidebarFor(User::factory()->role('Super Admin')->create());

    expect(array_column($groups, 'group'))->toBe(['overview', 'strategy_planning', 'projects_delivery', 'monitoring_evaluation', 'funding_finance', 'workspace', 'administration', 'you'])
        ->and($groups[0]['items'][0]['route'])->toBe('dashboard')
        ->and(array_column($groups[6]['items'], 'route'))->toContain('admin.users.index', 'activity.index', 'admin.cities.index')
        ->and(array_column($groups[3]['items'], 'route'))->toContain('report-templates.index', 'results.index')
        ->not->toContain('indicators.index', 'targets.index');
});

test('a Team Member sidebar leaves out the pages their role cannot open', function () {
    $routes = deskPageRoutes(User::factory()->role('Team Member')->create());

    expect($routes)->toContain('dashboard', 'security.edit', 'notification-settings.edit')
        ->not->toContain('admin.users.index', 'admin.accounts.index', 'admin.notification-settings.edit', 'transfers.index');
});

test('the rendered sidebar links only what the role may open', function () {
    $this->actingAs(User::factory()->role('Team Member')->create())
        ->get(route('dashboard'))
        ->assertSee('data-side-link="dashboard"', false)
        ->assertDontSee('data-side-link="admin.users.index"', false)
        ->assertDontSee('data-side-link="admin.accounts.index"', false);
});

test('the donor reports list is Report Tracker only: never an Ask page, still allowed for those who may open donor reports', function () {
    $employeeId = insertHrEmployee();
    $responsible = User::factory()->role('Team Member')->create(['employee_id' => $employeeId]);
    DonorReport::factory()->create(['responsible_employee_id' => $employeeId]);
    $destinations = app(Destinations::class);

    expect(deskPageRoutes($responsible))->not->toContain('donor-reports.index', 'monthly-reports.index')
        ->and(deskPageRoutes(User::factory()->role('Financial')->create()))->not->toContain('donor-reports.index', 'reporting-duties.index')
        ->and(deskPageRoutes(User::factory()->role('MEAL')->create()))->not->toContain('donor-reports.index')
        ->and($destinations->allows($responsible, 'donor-reports.index'))->toBeTrue()
        ->and($destinations->allows(User::factory()->role('Financial')->create(), 'donor-reports.index'))->toBeTrue()
        ->and($destinations->allows(User::factory()->role('MEAL')->create(), 'donor-reports.index'))->toBeTrue()
        ->and($destinations->allows(User::factory()->role('Team Member')->create(), 'donor-reports.index'))->toBeFalse();

    // Its address opens the Report Tracker: a responsible who may not open the Tracker is not offered it.
    $withoutTrackerId = insertHrEmployee();
    $withoutTracker = User::factory()->create(['employee_id' => $withoutTrackerId]);
    DonorReport::factory()->create(['responsible_employee_id' => $withoutTrackerId]);

    expect($withoutTracker->can('viewAny', DonorReport::class))->toBeTrue()
        ->and($destinations->allows($withoutTracker, 'donor-reports.index'))->toBeFalse();
});

test('the old My Reporting Duties address leads to My reporting duties in the Report Tracker', function () {
    $this->actingAs(User::factory()->role('Team Member')->create())
        ->get('/reporting-duties')
        ->assertRedirect(route('active-reports.index', ['kind' => 'duties']));
});

test('the retired indicator and target addresses permanently redirect to the framework', function (string $routeName) {
    $this->actingAs(User::factory()->role('Super Admin')->create())
        ->get(route($routeName))
        ->assertStatus(301)
        ->assertRedirect(route('results.index'));
})->with(['indicators.index', 'targets.index']);

test('the Report Tracker fronts the monthly and donor report lists: no sidebar links of their own, the builder is a button', function () {
    $user = User::factory()->role('Super Admin')->create();
    $destinations = app(Destinations::class);
    $groups = collect($destinations->sidebarFor($user))->keyBy('group');
    $items = collect($groups->get('monitoring_evaluation')['items'])->keyBy('route');

    expect($items->get('active-reports.index')['label'])->toBe('Report Tracker')
        ->and($items->keys()->all())->toContain('reports.monthly-matrix')->not->toContain('reports.index', 'monthly-reports.index', 'donor-reports.index', 'donor-reports.compose')
        ->and(deskPageRoutes($user))->toContain('active-reports.index')->not->toContain('monthly-reports.index', 'donor-reports.index', 'reports.index', 'donor-reports.compose')
        ->and($destinations->allows($user, 'monthly-reports.index'))->toBeTrue()
        ->and($destinations->allows($user, 'donor-reports.index'))->toBeTrue()
        ->and($destinations->currentFor($user, 'reports.show')['route'])->toBe('active-reports.index')
        ->and($destinations->currentFor($user, 'monthly-reports.show')['route'])->toBe('active-reports.index')
        ->and($destinations->currentFor($user, 'donor-reports.show')['route'])->toBe('active-reports.index')
        ->and($destinations->currentFor($user, 'donor-reports.compose')['route'])->toBe('active-reports.index');
});

test('the Report Tracker badge counts report, monthly report and donor report notifications', function () {
    expect(Destinations::badgeModulesOf('reports'))->toBe(['reports', 'monthly-reports', 'donor-reports'])
        ->and(Destinations::badgeModulesOf('tasks'))->toBe(['tasks'])
        ->and(Destinations::badgeModulesOf(null))->toBe([]);

    $this->actingAs(User::factory()->role('Super Admin')->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-side-module="reports,monthly-reports,donor-reports"', false);
});

test('funding pages follow the module permissions of each role', function () {
    $funding = ['donors.index', 'proposals.index', 'funding-agreements.index', 'transfers.index'];

    expect(deskPageRoutes(User::factory()->role('Financial')->create()))->toContain(...$funding)
        ->and(deskPageRoutes(User::factory()->role('Financial')->create()))->toContain('admin.accounts.index')
        ->and(deskPageRoutes(User::factory()->role('Public Relations Manager')->create()))->toContain('donors.index', 'proposals.index', 'funding-agreements.index')->not->toContain('transfers.index')
        ->and(array_intersect(deskPageRoutes(User::factory()->role('Team Member')->create()), $funding))->toBe([]);
});

test('every destination is a registered route', function () {
    foreach (deskPageRoutes(User::factory()->role('Super Admin')->create()) as $route) {
        expect(Route::has($route))->toBeTrue($route);
    }
});

test('the top bar links to the user guideline and the bug report form, both in a new tab', function () {
    $html = $this->actingAs(User::factory()->role('Team Member')->create())->get(route('dashboard'))->assertOk()->getContent();
    $xpath = new DOMXPath(tap(new DOMDocument, fn (DOMDocument $document) => $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING)));

    $guideline = $xpath->query('//*[@data-desk-top-bar]//a[@data-guideline]');
    $report = $xpath->query('//a[@data-report-bug]');

    expect($guideline)->toHaveCount(1)
        ->and($guideline->item(0)->getAttribute('target'))->toBe('_blank')
        ->and($report)->toHaveCount(1)
        ->and($report->item(0)->getAttribute('href'))->toBe('https://forms.gle/5QfGGarkeejAe3HS6')
        ->and($report->item(0)->getAttribute('target'))->toBe('_blank')
        ->and($report->item(0)->getAttribute('rel'))->toContain('noopener');
});

test('the logo link keeps a single accessible name while the light and dark logos swap', function () {
    $html = $this->actingAs(User::factory()->role('Team Member')->create())->get(route('dashboard'))->assertOk()->getContent();
    $xpath = new DOMXPath(tap(new DOMDocument, fn (DOMDocument $document) => $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING)));
    $logo = $xpath->query('//a[@data-desk-logo]');

    expect($logo)->toHaveCount(1)
        ->and($logo->item(0)->getAttribute('aria-label'))->toBe(__('desk.logo_label'))
        ->and($logo->item(0)->getAttribute('href'))->toBe(route('dashboard'));
});

test('the current page is the sidebar link it lights up, a register lighting up for its own sub-pages', function () {
    $user = User::factory()->role('Super Admin')->create();
    $destinations = app(Destinations::class);

    expect($destinations->currentFor($user, 'dashboard'))->toMatchArray(['route' => 'dashboard', 'group' => 'overview'])
        ->and($destinations->currentFor($user, 'projects.show'))->toMatchArray(['route' => 'projects.index', 'group' => 'projects_delivery', 'group_label' => __('navigation.group_projects_delivery')])
        ->and($destinations->currentFor($user, 'reports.monthly-matrix')['route'])->toBe('reports.monthly-matrix')
        ->and($destinations->currentFor($user, 'notifications.index'))->toBeNull();
});

test('the top bar says where you are: the sidebar group, then the current page', function () {
    $html = $this->actingAs(User::factory()->role('Super Admin')->create())->get(route('projects.index'))->assertOk()->getContent();
    $xpath = new DOMXPath(tap(new DOMDocument, fn (DOMDocument $document) => $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING)));

    $where = $xpath->query('//*[@data-desk-top-bar]//nav[@data-top-where]')->item(0);
    $page = $xpath->query('.//a', $where)->item(0);

    expect(trim($xpath->query('.//li[1]', $where)->item(0)->textContent))->toBe(__('navigation.group_projects_delivery'))
        ->and(trim($page->textContent))->toBe(__('common.projects'))
        ->and($page->getAttribute('href'))->toBe(route('projects.index'))
        ->and($page->getAttribute('aria-current'))->toBe('page');
});

test('the help menu holds the tour, the guideline and the bug report behind one button', function () {
    $html = $this->actingAs(User::factory()->role('Team Member')->create())->get(route('dashboard'))->assertOk()->getContent();
    $xpath = new DOMXPath(tap(new DOMDocument, fn (DOMDocument $document) => $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING)));

    $menu = $xpath->query('//*[@data-desk-top-bar]//*[@data-help-menu]')->item(0);

    expect($xpath->query('.//button[@data-help-trigger]', $menu)->item(0)->getAttribute('aria-haspopup'))->toBe('menu')
        ->and($xpath->query('.//*[@role="menu"]//*[@data-test="tour-start-button"]', $menu))->toHaveCount(1)
        ->and($xpath->query('.//*[@role="menu"]//a[@data-guideline]', $menu))->toHaveCount(1)
        ->and($xpath->query('.//*[@role="menu"]//a[@data-report-bug]', $menu))->toHaveCount(1);
});

test('the risk register is no longer in the sidebar, and the risk library is only for the MEAL Manager slot holder', function () {
    $general = User::factory()->role('General Manager')->create();

    expect(deskPageRoutes($general))->not->toContain('risks.index')
        ->and(deskPageRoutes($general))->not->toContain('admin.risk-library.index')
        ->and(deskPageRoutes(mealManager()))->toContain('admin.risk-library.index');
});

test('a super admin outside the MEAL Manager slot is not offered the risk library its route refuses', function () {
    $admin = User::factory()->role('Super Admin')->create();

    $this->actingAs($admin)->get(route('admin.risk-library.index'))->assertForbidden();

    expect(deskPageRoutes($admin))->not->toContain('admin.risk-library.index')
        ->and(app(PageCards::class)->allows($admin, 'admin.risk-library.index'))->toBeFalse()
        ->and(deskPageRoutes($admin))->toContain('admin.users.index');
});

test('the sidebar folds each group into one row and opens the group of the current page', function () {
    $this->actingAs(User::factory()->role('Super Admin')->create())
        ->get(route('projects.index'))
        ->assertSee('data-side-group-toggle="projects_delivery"', false)
        ->assertSee('data-side-group-toggle="administration"', false)
        ->assertDontSee('data-side-group-toggle="overview"', false)
        ->assertSee('x-data="{ open: true ||', false)
        ->assertSee('x-data="{ open: false ||', false)
        ->assertSee('data-side-link="projects.index"', false)
        ->assertSee('data-side-fly="projects_delivery"', false);
});

test('the sidebar redraws its unread badges when the bell announces new counts', function () {
    $this->actingAs(User::factory()->role('Super Admin')->create())
        ->get(route('projects.index'))
        ->assertSee('x-on:notification-counts.window="syncCounts(', false)
        ->assertSee('data-side-group-modules="', false)
        ->assertSee('data-side-module="', false);
});

test('every wire:navigate link prefetches on hover unless it already names a modifier', function () {
    $html = Blade::render('<a href="/a" wire:navigate>A</a><a href="/b" wire:navigate.preserve-scroll>B</a>');

    expect($html)->toContain('href="/a" wire:navigate.hover>')
        ->toContain('href="/b" wire:navigate.preserve-scroll>')
        ->not->toContain('wire:navigate.preserve-scroll.hover');
});
