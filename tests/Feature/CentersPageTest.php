<?php

use App\Enums\LocationState;
use App\Enums\ProposalKind;
use App\Enums\ProposalStatus;
use App\Models\Activity;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalChangeRequest;
use App\Models\ProposalLocation;
use App\Models\Risk;
use App\Models\Strategy;
use App\Models\User;
use App\Support\Desk\Destinations;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| The Centers register (spec 2026-12-09, revised 2026-12-10): every physical
| center the viewer may see, with filters, and add / edit / delete / stop
| through the proposal form's own path (SaveCenter, DeleteCenter,
| StopLocation). A center opens as its card on its proposal.
*/

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-06-15');

    $this->city = insertHrCity('Aleppo', 'حلب');
    $this->otherCity = insertHrCity('Homs', 'حمص');
    $this->hrCenter = insertHrCenter($this->city, 'Al-Waer Center', 'مركز الوعر');
    $this->responsible = insertHrEmployee($this->city);
    $this->program = Program::factory()->create();
    $this->otherProgram = Program::factory()->create();

    $this->funded = Proposal::factory()->running()->create(['name' => 'Funded water', 'planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-12-31']);
    $this->draft = Proposal::factory()->create(['name' => 'Draft schools', 'planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-12-31']);
    $this->fundedRow = pageCenterOn($this->funded, ['template_confirmed_at' => '2026-01-01 00:00:00'], approved: true);
    $this->draftRow = pageCenterOn($this->draft, ['city_id' => $this->otherCity, 'program_id' => $this->otherProgram->id]);
});

/**
 * A center of a proposal with one HR center (in its city), written without
 * recording activity, like the proposal form's fixtures.
 *
 * @param  array<string, mixed>  $attributes
 */
function pageCenterOn(Proposal $proposal, array $attributes = [], bool $approved = false, bool $withHrCenter = true): ProposalLocation
{
    $factory = $approved ? ProposalLocation::factory()->approved() : ProposalLocation::factory();
    $row = Activity::withoutRecording(fn (): ProposalLocation => $factory->create([
        'proposal_id' => $proposal->id,
        'city_id' => test()->city,
        'program_id' => test()->program->id,
        'responsible_employee_id' => test()->responsible,
        'target_beneficiaries' => 100,
        ...$attributes,
    ]));

    if ($withHrCenter && (int) $row->city_id === test()->city) {
        $row->centers()->create(['center_id' => test()->hrCenter]);
    }

    return $row->fresh();
}

function centersPage(User $user, array $query = []): Testable
{
    return Livewire::actingAs($user)->withQueryParams($query)->test('pages::centers.index');
}

test('guests are sent to sign in', function () {
    $this->get(route('centers.index'))->assertRedirect(route('login'));
});

test('someone without a proposal right cannot open the page and is not offered it', function () {
    $roleless = User::factory()->create();

    $this->actingAs($roleless)->get(route('centers.index'))->assertForbidden();

    expect(app(Destinations::class)->allows($roleless, 'centers.index'))->toBeFalse();
});

test('the sidebar offers Centers, right after Proposals, to the roles that may see centers', function () {
    $financial = userWithRole('Financial');
    $items = collect(app(Destinations::class)->sidebarFor($financial))->firstWhere('group', 'funding_finance')['items'];
    $routes = array_column($items, 'route');

    expect($routes[array_search('proposals.index', $routes, true) + 1])->toBe('centers.index')
        ->and(app(Destinations::class)->allows(userWithRole('Team Member'), 'centers.index'))->toBeTrue();

    $this->actingAs(userWithRole('Team Member'))
        ->get(route('dashboard'))
        ->assertSee('data-side-link="centers.index"', false);
});

test('the page opens in the desk frame with a way back to the desk', function () {
    $this->actingAs(userWithRole('Financial'))
        ->get(route('centers.index'))
        ->assertOk()
        ->assertSee('data-desk-register', false)
        ->assertSee('href="'.route('dashboard').'"', false)
        ->assertSee('data-center-row="'.$this->fundedRow->id.'"', false);
});

test('a Team Member sees only the centers of funded proposals and cannot add, change or delete one', function () {
    $member = userWithRole('Team Member');

    centersPage($member)
        ->assertSeeHtml('data-center-row="'.$this->fundedRow->id.'"')
        ->assertDontSeeHtml('data-center-row="'.$this->draftRow->id.'"')
        ->assertDontSeeHtml('data-test="create-center-button"')
        ->assertDontSeeHtml('data-test="center-edit-'.$this->fundedRow->id.'"')
        ->assertDontSeeHtml('data-test="center-delete-'.$this->fundedRow->id.'"')
        ->assertDontSeeHtml('data-test="center-stop-'.$this->fundedRow->id.'"');

    centersPage($member)->call('openCreateCenter')->assertForbidden();
    centersPage($member)->call('openEditCenter', $this->fundedRow->id)->assertForbidden();
    centersPage($member)->call('confirmDeleteCenter', $this->fundedRow->id)->assertForbidden();
    // A center the viewer cannot see is not found at all.
    centersPage($member)->call('openEditCenter', $this->draftRow->id)->assertNotFound();
});

test('a Team Member also sees a center they answer for on a proposal still in the pipeline', function () {
    $member = User::factory()->role('Team Member')->create(['employee_id' => $this->responsible]);

    centersPage($member)
        ->assertSeeHtml('data-center-row="'.$this->draftRow->id.'"')
        ->assertSeeHtml('data-center-row="'.$this->fundedRow->id.'"');
});

test('a responsible only on funded proposals is not offered Add a center', function () {
    $employee = insertHrEmployee($this->city, 'Rami', 'Nasser', 'رامي', 'ناصر');
    pageCenterOn($this->funded, ['responsible_employee_id' => $employee, 'program_id' => $this->otherProgram->id], approved: true);
    $member = User::factory()->role('Team Member')->create(['employee_id' => $employee]);

    centersPage($member)->assertDontSeeHtml('data-test="create-center-button"');
    centersPage($member)->call('openCreateCenter')->assertForbidden();
});

test('a program manager sees the program\'s centers only once the proposal is funded', function () {
    $employee = insertHrEmployee($this->city, 'Huda', 'Karim', 'هدى', 'كريم');
    $this->otherProgram->forceFill(['manager_id' => $employee])->save();
    $fundedOfProgram = pageCenterOn($this->funded, ['program_id' => $this->otherProgram->id, 'city_id' => $this->otherCity], approved: true);
    $manager = User::factory()->role('Team Member')->create(['employee_id' => $employee]);

    centersPage($manager)
        ->assertSeeHtml('data-center-row="'.$fundedOfProgram->id.'"')
        ->assertDontSeeHtml('data-center-row="'.$this->draftRow->id.'"');

    centersPage($manager)->call('openStopCenter', $this->draftRow->id)->assertNotFound();
});

test('each center shows its place, proposal, state word with an icon, responsible and beneficiaries, and opens its card', function () {
    $page = centersPage(userWithRole('Financial'))
        ->assertSeeHtml('data-center-state="'.LocationState::Running->value.'"')
        ->assertSeeHtml('data-center-state="'.LocationState::NotFunded->value.'"')
        ->assertSee(LocationState::Running->label())
        ->assertSee('Al-Waer Center')
        ->assertSee('Funded water')
        ->assertSee('Sami Haddad')
        ->assertSee(__('centers.card.accepted'))
        ->assertSeeHtml('href="'.$this->fundedRow->url().'"');

    expect($this->fundedRow->url())->toEndWith('#center-'.$this->fundedRow->id);

    // Running centers come first.
    expect(array_column($page->instance()->centerCards, 'id'))->toBe([$this->fundedRow->id, $this->draftRow->id]);
});

test('a center with no HR center reads Center not set, and field work says so', function () {
    $notSet = pageCenterOn($this->draft, ['program_id' => $this->otherProgram->id], withHrCenter: false);
    $fieldWork = pageCenterOn($this->funded, ['program_id' => $this->otherProgram->id, 'city_wide' => true], withHrCenter: false);

    $cards = collect(centersPage(userWithRole('Financial'))->instance()->centerCards)->keyBy('id');

    expect($cards[$notSet->id]['name'])->toEndWith(__('centers.card.center_not_set'))
        ->and($cards[$fieldWork->id]['name'])->toEndWith(__('proposals.location_field_work'));
});

test('the filters narrow the list', function (Closure $query, Closure $expected) {
    $user = User::factory()->role('Financial')->create(['employee_id' => insertHrEmployee($this->otherCity, 'Lina', 'Saleh', 'لينا', 'صالح')]);
    $ids = array_column(centersPage($user, $query())->instance()->centerCards, 'id');

    expect($ids)->toBe($expected());
})->with([
    'search a proposal name' => [fn () => ['search' => 'schools'], fn () => [test()->draftRow->id]],
    'search an HR center name' => [fn () => ['search' => 'Waer'], fn () => [test()->fundedRow->id]],
    'search a city in Arabic' => [fn () => ['search' => 'حمص'], fn () => [test()->draftRow->id]],
    'state' => [fn () => ['state' => LocationState::Running->value], fn () => [test()->fundedRow->id]],
    'program' => [fn () => ['program' => (string) test()->otherProgram->id], fn () => [test()->draftRow->id]],
    'city' => [fn () => ['city' => (string) test()->city], fn () => [test()->fundedRow->id]],
    'proposal' => [fn () => ['proposal' => (string) test()->draft->id], fn () => [test()->draftRow->id]],
    'responsible' => [fn () => ['responsible' => (string) test()->responsible], fn () => [test()->fundedRow->id, test()->draftRow->id]],
    'only mine, when the viewer answers for none' => [fn () => ['mine' => true], fn () => []],
]);

test('a Financial user adds a center to a proposal still in the pipeline and it is saved at once', function () {
    $financial = userWithRole('Financial');

    centersPage($financial)
        ->call('openCreateCenter')
        ->assertSet('showCenterModal', true)
        ->assertSeeHtml('data-test="center-form-modal"')
        ->set('centerForm.proposal_id', (string) $this->draft->id)
        ->set('centerForm.city_id', (string) $this->city)
        ->set('centerForm.program_id', (string) $this->otherProgram->id)
        ->set('centerForm.center_ids', [(string) $this->hrCenter])
        ->set('centerForm.responsible_employee_id', (string) $this->responsible)
        ->set('centerForm.target_beneficiaries', '40')
        ->set('centerForm.target_men', '10')
        ->set('centerForm.target_women', '10')
        ->set('centerForm.target_boys', '10')
        ->set('centerForm.target_girls', '10')
        ->assertDontSeeHtml('data-test="center-form-reason"')
        ->call('saveCenter')
        ->assertHasNoErrors()
        ->assertSet('showCenterModal', false)
        ->assertDispatched('toast-show', fn (string $name, array $params): bool => data_get($params, 'slots.text') === __('centers.page.toast.saved'));

    $saved = ProposalLocation::query()->where('proposal_id', $this->draft->id)->where('program_id', $this->otherProgram->id)->where('city_id', $this->city)->sole();

    expect($saved->centerIds())->toBe([$this->hrCenter])
        ->and($saved->target_beneficiaries)->toBe(40)
        ->and(ProposalChangeRequest::query()->count())->toBe(0);
});

test('a change on an approved proposal needs a reason and becomes a change request', function () {
    $component = centersPage(userWithRole('General Manager'))
        ->call('openEditCenter', $this->fundedRow->id)
        ->assertSet('centerForm.proposal_id', (string) $this->funded->id)
        ->assertSeeHtml('data-test="center-form-request-note"')
        ->assertSeeHtml('data-test="center-form-card-link"')
        ->set('centerForm.target_beneficiaries', '150')
        ->call('saveCenter')
        ->assertHasErrors(['centerForm.reason' => 'required']);

    $component->set('centerForm.reason', 'The donor raised the target.')
        ->call('saveCenter')
        ->assertHasNoErrors()
        ->assertSet('showCenterModal', false)
        ->assertDispatched('toast-show', fn (string $name, array $params): bool => data_get($params, 'slots.text') === __('centers.page.toast.requested'));

    expect(ProposalChangeRequest::query()->where('proposal_id', $this->funded->id)->count())->toBe(1)
        ->and($this->fundedRow->fresh()->target_beneficiaries)->toBe(100);
});

test('an error from the proposal form lands on the dialog field', function () {
    centersPage(userWithRole('Financial'))
        ->call('openCreateCenter')
        ->set('centerForm.proposal_id', (string) $this->draft->id)
        // The draft already has a center for this city and program.
        ->set('centerForm.city_id', (string) $this->otherCity)
        ->set('centerForm.program_id', (string) $this->otherProgram->id)
        ->set('centerForm.responsible_employee_id', (string) $this->responsible)
        ->set('centerForm.city_wide', true)
        ->call('saveCenter')
        ->assertHasErrors(['centerForm.city_id'])
        ->assertSet('showCenterModal', true);
});

test('a center of an unapproved proposal is deleted; one of an approved proposal offers Stop instead', function () {
    $second = pageCenterOn($this->draft, ['program_id' => $this->otherProgram->id]);
    // Stopping is a center manager's right (proposals.manage-centers): the General Manager holds both.
    $generalManager = userWithRole('General Manager');

    centersPage($generalManager)
        ->assertSeeHtml('data-test="center-delete-'.$second->id.'"')
        ->assertDontSeeHtml('data-test="center-delete-'.$this->fundedRow->id.'"')
        ->assertSeeHtml('data-test="center-stop-'.$this->fundedRow->id.'"')
        ->call('confirmDeleteCenter', $second->id)
        ->assertSet('showCenterDelete', true)
        ->call('deleteCenter')
        ->assertSet('showCenterDelete', false)
        ->assertDispatched('toast-show', fn (string $name, array $params): bool => data_get($params, 'slots.text') === __('centers.page.toast.deleted'));

    expect(ProposalLocation::query()->whereKey($second->id)->exists())->toBeFalse();

    centersPage($generalManager)->call('confirmDeleteCenter', $this->fundedRow->id)->assertForbidden();
});

test('Delete is offered only for a center the proposal form would let go', function () {
    $onlyCenter = pageCenterOn(Proposal::factory()->create(['name' => 'Lone draft']));
    $withRisk = pageCenterOn($this->draft, ['program_id' => Program::factory()->create()->id]);
    Risk::factory()->create(['proposal_location_id' => $withRisk->id, 'proposal_id' => $this->draft->id, 'program_id' => null]);

    centersPage(userWithRole('Financial'))
        ->assertSeeHtml('data-center-row="'.$onlyCenter->id.'"')
        ->assertDontSeeHtml('data-test="center-delete-'.$onlyCenter->id.'"')
        ->assertDontSeeHtml('data-test="center-delete-'.$withRisk->id.'"')
        ->assertSeeHtml('data-test="center-delete-'.$this->draftRow->id.'"');
});

test('a proposal the dialog does not offer is refused', function () {
    $payroll = Proposal::factory()->create(['kind' => ProposalKind::Payroll]);

    $component = centersPage(userWithRole('Financial'))
        ->call('openCreateCenter')
        ->set('centerForm.proposal_id', (string) $payroll->id)
        ->set('centerForm.city_id', (string) $this->city)
        ->call('saveCenter')
        ->assertHasErrors(['centerForm.proposal_id']);

    expect($component->instance()->centerFormProposal)->toBeNull()
        ->and(ProposalLocation::query()->where('proposal_id', $payroll->id)->exists())->toBeFalse();
});

test('the state filter reads in SQL exactly what each center\'s state says', function () {
    $fixtures = [
        pageCenterOn($this->funded, ['city_id' => insertHrCity('C1', 'م1')], approved: true),
        pageCenterOn($this->funded, ['city_id' => insertHrCity('C2', 'م2'), 'template_confirmed_at' => '2026-01-01 00:00:00', 'joined_on' => '2026-09-01'], approved: true),
        pageCenterOn($this->funded, ['city_id' => insertHrCity('C3', 'م3'), 'template_confirmed_at' => '2026-01-01 00:00:00', 'stopped_on' => '2026-05-01', 'stopped_reason' => 'Closed'], approved: true),
        pageCenterOn(Proposal::factory()->create(['status' => ProposalStatus::Completed, 'planned_date_begin' => '2025-01-01', 'planned_date_end' => '2025-12-31']), approved: true),
        pageCenterOn(Proposal::factory()->running()->create(['planned_date_begin' => '2025-01-01', 'planned_date_end' => '2026-03-31']), ['template_confirmed_at' => '2026-01-01 00:00:00'], approved: true),
        Activity::withoutRecording(fn () => ProposalLocation::factory()->ownerRejected()->create(['proposal_id' => $this->funded->id, 'city_id' => insertHrCity('C4', 'م4')])),
        Activity::withoutRecording(fn () => ProposalLocation::factory()->complete()->create(['proposal_id' => $this->funded->id, 'city_id' => insertHrCity('C5', 'م5')])),
    ];
    $financial = userWithRole('Financial');
    $rows = ProposalLocation::query()->get();
    $seen = [];

    foreach (LocationState::cases() as $state) {
        $expected = $rows->filter(fn (ProposalLocation $row): bool => $row->state() === $state)->modelKeys();
        sort($expected);
        $found = array_column(centersPage($financial, ['state' => $state->value])->instance()->centerCards, 'id');
        sort($found);

        expect($found)->toBe($expected, $state->value);

        if ($expected !== []) {
            $seen[] = $state;
        }
    }

    expect(count($seen))->toBeGreaterThanOrEqual(7)
        ->and(count($fixtures))->toBe(7);
});

test('a center of an approved proposal is stopped one HR center at a time, with a reason', function () {
    centersPage(userWithRole('General Manager'))
        ->call('openStopCenter', $this->fundedRow->id)
        ->assertSet('showCenterStop', true)
        ->assertSet('stopHrCenterId', (string) $this->hrCenter)
        ->set('stopOn', '2026-06-10')
        ->call('saveStopCenter')
        ->assertHasErrors(['stopReason' => 'required'])
        ->set('stopReason', 'Closed by HR')
        ->call('saveStopCenter')
        ->assertHasNoErrors()
        ->assertSet('showCenterStop', false);

    $center = $this->fundedRow->centers()->sole();

    expect($center->stopped_on?->toDateString())->toBe('2026-06-10')
        ->and($center->stopped_reason)->toBe('Closed by HR')
        ->and($this->fundedRow->fresh()->state())->toBe(LocationState::Stopped);
});

test('a stopped center runs again from its card, one HR center at a time, like on its proposal', function () {
    $this->fundedRow->centers()->where('center_id', $this->hrCenter)->update(['stopped_on' => '2026-06-10', 'stopped_reason' => 'Closed by HR']);
    $generalManager = userWithRole('General Manager');

    centersPage($generalManager)
        ->assertSeeHtml('data-test="center-restart-'.$this->fundedRow->id.'"')
        ->assertDontSeeHtml('data-test="center-stop-'.$this->fundedRow->id.'"')
        ->call('openRestartCenter', $this->fundedRow->id)
        ->assertSet('showCenterStop', true)
        ->assertSet('stopMode', 'restart')
        ->assertSet('stopHrCenterId', (string) $this->hrCenter)
        ->assertSee(__('centers.stop.restart_title', ['name' => $this->fundedRow->label()]))
        ->assertDontSeeHtml('data-test="center-stop-reason"')
        ->call('saveStopCenter')
        ->assertHasNoErrors()
        ->assertSet('showCenterStop', false)
        ->assertDispatched('toast-show', fn (string $name, array $params): bool => data_get($params, 'slots.text') === __('centers.stop.restarted'));

    $center = $this->fundedRow->centers()->sole();

    expect($center->stopped_on)->toBeNull()
        ->and($center->stopped_reason)->toBeNull()
        ->and($this->fundedRow->fresh()->state())->toBe(LocationState::Running)
        ->and(Activity::query()->where('event', 'location.restarted')->where('subject_id', $this->fundedRow->id)->exists())->toBeTrue();
});

test('Run again is offered only on a center with a stop date, to someone who may stop it', function () {
    centersPage(userWithRole('General Manager'))
        ->assertSeeHtml('data-test="center-stop-'.$this->fundedRow->id.'"')
        ->assertDontSeeHtml('data-test="center-restart-'.$this->fundedRow->id.'"');

    $this->fundedRow->centers()->where('center_id', $this->hrCenter)->update(['stopped_on' => '2026-06-10', 'stopped_reason' => 'Closed by HR']);
    $teamMember = userWithRole('Team Member');

    centersPage($teamMember)->assertDontSeeHtml('data-test="center-restart-'.$this->fundedRow->id.'"');
    centersPage($teamMember)->call('openRestartCenter', $this->fundedRow->id)->assertForbidden();

    expect($this->fundedRow->centers()->sole()->stopped_on?->toDateString())->toBe('2026-06-10');
});

test('?strategy= keeps the centers of that strategy\'s programs, as a removable chip', function () {
    $strategy = Strategy::factory()->create(['name' => 'Water first']);
    $this->program->update(['strategy_id' => $strategy->id]);
    $this->otherProgram->update(['strategy_id' => Strategy::factory()->create()->id]);
    $financial = userWithRole('Financial');

    $page = centersPage($financial, ['strategy' => (string) $strategy->id])
        ->assertSeeHtml('data-strategy-filter-chip')
        ->assertSee(__('strategies.strategy_filter', ['name' => 'Water first']));

    expect(array_column($page->instance()->centerCards, 'id'))->toBe([$this->fundedRow->id])
        ->and($page->instance()->filtersAreActive())->toBeTrue();

    $page->call('clearStrategyFilter')
        ->assertSet('strategy', '')
        ->assertDontSeeHtml('data-strategy-filter-chip');

    expect(array_column($page->instance()->centerCards, 'id'))->toEqualCanonicalizing([$this->fundedRow->id, $this->draftRow->id])
        ->and(array_column(centersPage($financial, ['strategy' => '999999'])->instance()->centerCards, 'id'))->toEqualCanonicalizing([$this->fundedRow->id, $this->draftRow->id]);
});

test('the query count stays flat as centers grow', function () {
    $financial = userWithRole('Financial');
    $count = function () use ($financial): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        centersPage($financial)->assertSeeHtml('data-centers-list')->set('state', LocationState::Running->value)->set('search', 'City');

        return $queries;
    };

    $count();
    $few = $count();

    foreach (range(1, 30) as $index) {
        $proposal = $index % 2 === 0 ? $this->funded : $this->draft;
        $city = insertHrCity('City '.$index, 'مدينة '.$index);
        pageCenterOn($proposal, ['city_id' => $city], approved: $index % 2 === 0);
    }

    $count();
    $many = $count();

    expect(ProposalLocation::query()->count())->toBe(32)
        ->and($many)->toBeLessThanOrEqual($few + 2);
});

test('only the first cards are drawn; Show more adds the next page', function () {
    foreach (range(1, 31) as $index) {
        pageCenterOn($this->draft, ['city_id' => insertHrCity('Town '.$index, 'بلدة '.$index)]);
    }

    centersPage(userWithRole('Financial'))
        ->assertSeeHtml('data-test="centers-load-more"')
        ->assertSee(__('centers.page.shown_count', ['shown' => 30, 'total' => 33]))
        ->call('loadMoreCenters')
        ->assertSee(__('centers.page.shown_count', ['shown' => 33, 'total' => 33]))
        ->assertDontSeeHtml('data-test="centers-load-more"');
});

test('the page reads in arabic', function () {
    App::setLocale('ar');

    centersPage(userWithRole('Financial'))
        ->assertSee(__('common.centers'))
        ->assertSee('مركز الوعر')
        ->assertSee(LocationState::Running->label())
        ->assertSee(__('centers.page.only_mine'))
        ->assertDontSee('Project')
        ->assertDontSee('مشروع');
});
