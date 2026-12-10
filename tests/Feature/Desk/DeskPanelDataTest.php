<?php

use App\Enums\ArStatus;
use App\Enums\MonthlyReportStatus;
use App\Enums\ProposalStatus;
use App\Enums\ReportTemplateStatus;
use App\Enums\ResultType;
use App\Enums\TaskStatus;
use App\Models\Activity;
use App\Models\Donor;
use App\Models\DonorProposal;
use App\Models\DonorReport;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\MonthlyReport;
use App\Models\PlanIndicator;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\ReportTemplate;
use App\Models\Result;
use App\Models\Task;
use App\Models\TransfersTracking;
use App\Models\User;
use App\Notifications\SubjectLinks;
use App\Support\MonthlyReportNames;
use Database\Seeders\RolesAndPermissionsSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-09-15 09:00:00');
});

test('a project with a late monthly report is off track, one with a report waiting for MEAL needs a look', function () {
    $late = placeRowFrom(['name' => 'Late Wells']);
    reportAtRow($late, ['period' => '2026-07-01']);
    $soon = placeRowFrom(['name' => 'Soon Clinic']);
    reportAtRow($soon, ['period' => '2026-08-01', 'status' => MonthlyReportStatus::Submitted]);
    $calm = placeRowFrom(['name' => 'Calm School']);

    $panel = Livewire::actingAs(User::factory()->role('General Manager')->create())->test('desk.panels.projects', ['size' => 'XL'])->call('setScope', 'all');
    $lines = $panel->instance()->lines;

    expect($lines[$late->id]['health'])->toBe('bad')
        ->and($lines[$soon->id]['health'])->toBe('warn')
        ->and($lines[$calm->id]['health'])->toBe('good');

    $panel->assertSeeInOrder(['Late Wells', 'Soon Clinic', 'Calm School']);
})->skip('Removed with the project page (spec 2026-12-09): the desk\'s Every project and Project flow cards are deleted (decision 3)');

/*
| Desk page review, 6 Nov 2026: DISC Homs read "129 days late" and
| "On track" on the same row, and Project flow said "all on track" while
| the projects register counted 6 overdue and two rows needed a look.
*/

test('an active project past its end date is off track on the panel and late in the flow', function () {
    $ended = placeRowFrom(['name' => 'Ended Clinic', 'start_date' => '2025-01-01', 'end_date' => '2026-06-30'], 'active', Proposal::factory()->create(['status' => ProposalStatus::Approved]));
    $running = placeRowFrom(['name' => 'Running Clinic', 'start_date' => '2025-01-01', 'end_date' => '2027-06-30'], 'active');
    $closed = placeRowFrom(['start_date' => '2025-01-01', 'end_date' => '2026-06-30'], 'closed');
    $viewer = User::factory()->role('General Manager')->create();

    $lines = Livewire::actingAs($viewer)->test('desk.panels.projects', ['size' => 'XL'])->call('setScope', 'all')->instance()->lines;

    expect($lines[$ended->id]['health'])->toBe('bad')
        ->and($lines[$running->id]['health'])->toBe('good')
        ->and($lines[$closed->id]['health'])->toBe('good');

    Livewire::actingAs($viewer)->test('desk.panels.flow', ['size' => 'XL'])
        ->assertSeeText(trans_choice('desk-cards.flow.late', 1, ['count' => 1]))
        ->assertDontSeeText(__('desk-cards.flow.all_on_track'));
})->skip('Removed with the project page (spec 2026-12-09): the desk\'s Every project and Project flow cards are deleted (decision 3)');

test('the flow headline counts projects that need a look instead of calling them on track', function () {
    $soon = placeRowFrom(['start_date' => '2025-01-01', 'end_date' => '2027-06-30'], 'active');
    reportAtRow($soon, ['period' => '2026-08-01', 'status' => MonthlyReportStatus::Submitted]);

    Livewire::actingAs(User::factory()->role('General Manager')->create())->test('desk.panels.flow', ['size' => 'XL'])
        ->assertSeeText(trans_choice('desk-cards.flow.watch', 1, ['count' => 1]))
        ->assertDontSeeText(__('desk-cards.flow.all_on_track'));
})->skip('Removed with the project page (spec 2026-12-09): the desk\'s Every project and Project flow cards are deleted (decision 3)');

test('an approved proposal is staged by how far its project got: acknowledgement, template, running, closing', function () {
    $stageOf = function (string $status, ?string $endDate = null): ProposalLocation {
        $proposal = Proposal::factory()->create(['status' => ProposalStatus::Approved]);

        return placeRowFrom(['start_date' => '2025-01-01', 'end_date' => $endDate], $status, $proposal);
    };
    $draft = $stageOf('draft');
    $approved = $stageOf('approved', '2027-06-30');
    $running = $stageOf('active', '2027-06-30');
    $ended = $stageOf('active', '2026-06-30');

    $lines = Livewire::actingAs(User::factory()->role('General Manager')->create())->test('desk.panels.projects', ['size' => 'XL'])->call('setScope', 'all')->instance()->lines;

    expect($lines[$draft->id]['stage'])->toBe(3)
        ->and($lines[$approved->id]['stage'])->toBe(4)
        ->and($lines[$running->id]['stage'])->toBe(5)
        ->and($lines[$ended->id]['stage'])->toBe(6);
})->skip('Removed with the project page (spec 2026-12-09): the desk\'s Every project and Project flow cards are deleted (decision 3)');

test('a project the donor approved but with no dates says the dates are missing, not that it waits for a donor', function () {
    placeRowFrom(['name' => 'Undated Clinic', 'start_date' => null, 'end_date' => null], 'active', Proposal::factory()->create(['status' => ProposalStatus::Approved]));
    placeRowFrom(['name' => 'Early Clinic'], null, Proposal::factory()->create(['status' => ProposalStatus::ProposalDraft]));

    $html = Livewire::actingAs(User::factory()->role('General Manager')->create())->test('desk.panels.projects', ['size' => 'XL'])->call('setScope', 'all')->html();

    expect(substr_count($html, 'data-dates-not-set'))->toBe(1)
        ->and(substr_count($html, __('desk.no_dates_yet')))->toBe(1);
})->skip('Removed with the project page (spec 2026-12-09): the desk\'s Every project and Project flow cards are deleted (decision 3)');

test('a project takes its stage from its leading proposal', function () {
    $proposal = Proposal::factory()->create(['status' => ProposalStatus::ProposalReview]);
    $row = placeRowFrom([], null, $proposal);

    $lines = Livewire::actingAs(User::factory()->role('General Manager')->create())->test('desk.panels.projects', ['size' => 'XL'])->instance()->lines;

    expect($lines[$row->id]['stage'])->toBe(2);
})->skip('Removed with the project page (spec 2026-12-09): the desk\'s Every project and Project flow cards are deleted (decision 3)');

test('the stepper moves a task assigned to me up to under review, never to done', function () {
    $me = userWithRole('Team Member', insertHrEmployee());
    $mine = Activity::withoutRecording(function () use ($me): Task {
        $task = Task::factory()->create(['title' => 'Mine to finish', 'due_date' => '2026-09-20']);
        $task->taskAssignees()->delete();
        $task->taskAssignees()->create(['employee_id' => $me->employee_id]);

        return $task;
    });

    Livewire::actingAs($me)->test('desk.panels.tasks', ['size' => 'L'])
        ->assertSeeHtml("move({$mine->id}, 'under review')")
        ->call('move', $mine->id, TaskStatus::Done->value);

    expect($mine->fresh()->status)->not->toBe(TaskStatus::Done);

    Livewire::actingAs($me)->test('desk.panels.tasks', ['size' => 'L'])
        ->call('move', $mine->id, TaskStatus::UnderReview->value);

    expect($mine->fresh()->status)->toBe(TaskStatus::UnderReview);
});

test('the tasks card filters by the four phases only, starting on To do', function () {
    $me = userWithRole('Team Member', insertHrEmployee());
    Task::factory()->create(['title' => 'Still to do', 'created_by' => $me->id]);
    Task::factory()->create(['title' => 'Being done', 'created_by' => $me->id, 'status' => TaskStatus::InProgress]);

    $card = Livewire::actingAs($me)->test('desk.panels.tasks', ['size' => 'L'])
        ->assertSet('filter', TaskStatus::Todo->value)
        ->assertSee('Still to do')
        ->assertDontSee('Being done')
        ->assertDontSeeHtml("setFilter('open')");

    foreach (TaskStatus::cases() as $phase) {
        $card->assertSeeHtml("setFilter('{$phase->value}')");
    }

    $card->call('setFilter', 'open')->assertSet('filter', TaskStatus::Todo->value)
        ->call('setFilter', TaskStatus::InProgress->value)->assertSee('Being done')->assertDontSee('Still to do');
});

test('a task outside the viewer\'s list cannot be completed from the panel', function () {
    $me = userWithRole('Team Member', insertHrEmployee());
    $other = Task::factory()->create(['title' => 'Somebody else']);

    Livewire::actingAs($me)->test('desk.panels.tasks', ['size' => 'L'])->call('move', $other->id, TaskStatus::Done->value);

    expect($other->fresh()->status)->not->toBe(TaskStatus::Done);
});

test('waiting on others lists my monthly reports at MEAL and my late tasks held by others', function () {
    $me = userWithRole('Managers', insertHrEmployee());
    $colleague = insertHrEmployee(firstNameEn: 'Rana');
    // The panel names a report by its template's place (Y-18).
    $row = placeRowFrom(['name' => 'Aleppo Wells', 'user_id' => $me->employee_id]);
    $report = MonthlyReport::factory()->submitted()->create(['report_template_id' => templateAtRow($row)->id, 'period' => '2026-08-01', 'submitted_by' => $me->id]);
    Activity::withoutRecording(function () use ($me, $colleague): void {
        $task = Task::factory()->create(['title' => 'Book the venue', 'due_date' => '2026-09-01', 'created_by' => $me->id]);
        $task->taskAssignees()->delete();
        $task->taskAssignees()->create(['employee_id' => $colleague]);
    });

    Livewire::actingAs($me)->test('desk.panels.waiting', ['size' => 'M'])
        ->assertSee('Book the venue')
        ->assertSee(app(MonthlyReportNames::class)->place($report->template));
});

test('donor reporting shows every open report to agreement viewers and only one\'s own to others', function () {
    $employeeId = insertHrEmployee();
    $responsible = userWithRole('Team Member', $employeeId);
    DonorReport::factory()->create(['title' => 'Mine to write', 'responsible_employee_id' => $employeeId, 'due_on' => '2026-09-30']);
    DonorReport::factory()->create(['title' => 'Someone else\'s', 'due_on' => '2026-09-30']);

    Livewire::actingAs($responsible)->test('desk.panels.duties', ['size' => 'M'])
        ->assertSee('Mine to write')
        ->assertDontSee('Someone else');

    Livewire::actingAs(userWithRole('Financial'))->test('desk.panels.duties', ['size' => 'M'])
        ->assertSee('Mine to write')
        ->assertSee('Someone else');
});

test('To validate and Donor report duties open in full on their Report Tracker view, never for someone who may not open it', function () {
    $openInFull = fn (string $url): array => ['<a href="'.e($url).'"', 'data-panel-register'];

    Livewire::actingAs(userWithRole('MEAL'))->test('desk.panels.validate', ['size' => 'M'])
        ->assertSeeHtmlInOrder($openInFull(route('active-reports.index', ['kind' => 'duties'])));

    Livewire::actingAs(userWithRole('Financial'))->test('desk.panels.duties', ['size' => 'M'])
        ->assertSeeHtmlInOrder($openInFull(route('active-reports.index', ['kind' => 'donor'])));

    $employeeId = insertHrEmployee();
    DonorReport::factory()->create(['title' => 'Mine without the Tracker', 'responsible_employee_id' => $employeeId, 'due_on' => '2026-09-30']);

    Livewire::actingAs(User::factory()->create(['employee_id' => $employeeId]))->test('desk.panels.duties', ['size' => 'M'])
        ->assertSee('Mine without the Tracker')
        ->assertDontSeeHtml('data-panel-register');
});

test('department deliverables show the Media Team media work only and hide finance work from those without money', function () {
    Task::factory()->mediaDeliverable()->forProposal(Proposal::factory()->create())->create(['title' => 'Shoot the opening']);
    Task::factory()->financial()->forProposal(Proposal::factory()->create())->create(['title' => 'Pay the contractor']);

    Livewire::actingAs(userWithRole('Media Team'))->test('desk.panels.deliverables', ['size' => 'M'])
        ->assertDontSee('Pay the contractor');

    Livewire::actingAs(userWithRole('Financial'))->test('desk.panels.deliverables', ['size' => 'M'])
        ->assertSee('Pay the contractor')
        ->assertDontSee('Shoot the opening');
});

test('the projects panel opens on the dates lens and keeps start and end under the name in every lens', function () {
    placeRowFrom(['name' => 'Aleppo Wells', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
    placeRowFrom(['name' => 'Undated Clinic', 'start_date' => null, 'end_date' => null]);

    Livewire::actingAs(User::factory()->role('General Manager')->create())->test('desk.panels.projects', ['size' => 'XL'])
        ->assertSet('lens', 'dates')
        ->assertSeeHtml('data-lens="dates"')
        ->call('setLens', 'stage')
        ->assertSeeHtml('data-lens="stage"')
        ->assertSee('Jan 2026 → Dec 2026')
        ->assertSee('— → —')
        ->call('setLens', 'nonsense')
        ->assertSet('lens', 'dates');
})->skip('Removed with the project page (spec 2026-12-09): the desk\'s Every project and Project flow cards are deleted (decision 3)');

test('a target behind links to its indicator and to its place', function () {
    // Y-16 (D-93): an instance scoped to a place names and links that place.
    $row = placeRowFrom(['name' => 'Aleppo Wells']);
    $indicator = Indicator::factory()->create([
        'proposal_location_id' => $row->id,
        'name' => 'People reached',
        'baseline' => 0,
        'target' => 1000,
    ]);
    $user = User::factory()->role('Super Admin')->create();
    insertIndicatorProgress($indicator->id, $user->id, '2026-03-31', '10.00');

    Livewire::actingAs($user)->test('desk.panels.targets', ['size' => 'L'])
        ->assertSeeHtml('href="'.app(SubjectLinks::class)->routeFor('indicator', $indicator->id).'" wire:navigate')
        ->assertSeeHtml('href="'.$row->url().'" wire:navigate')
        ->assertSee('People reached')
        ->assertSee($row->label());
});

test('someone who owns no place sees every place without picking a scope', function () {
    placeRowFrom(['name' => 'Aleppo Wells']);

    Livewire::actingAs(userWithRole('General Manager', insertHrEmployee()))->test('desk.panels.projects', ['size' => 'XL'])
        ->assertSee('Aleppo Wells')
        ->assertDontSeeHtml('data-model="scope"');
})->skip('Removed with the project page (spec 2026-12-09): the desk\'s Every project and Project flow cards are deleted (decision 3)');

test('an owner starts on every project and can narrow to their own', function () {
    $owner = userWithRole('Managers', insertHrEmployee());
    placeRowFrom(['name' => 'My Wells', 'user_id' => $owner->employee_id]);
    placeRowFrom(['name' => 'Their Clinic']);

    Livewire::actingAs($owner)->test('desk.panels.projects', ['size' => 'XL'])
        ->assertSee('My Wells')
        ->assertSee('Their Clinic')
        ->call('setScope', 'mine')
        ->assertSee('My Wells')
        ->assertDontSee('Their Clinic');
})->skip('Removed with the project page (spec 2026-12-09): the desk\'s Every project and Project flow cards are deleted (decision 3)');

test('the pipeline names the donor a proposal is written for before any agreement is signed', function () {
    $donor = Donor::factory()->create(['name' => 'Caritas Poland']);
    Proposal::factory()->create(['name' => 'Winter shelter repairs', 'donor_id' => $donor->id, 'status' => ProposalStatus::ProposalReview]);

    Livewire::actingAs(User::factory()->role('General Manager')->create())->test('desk.panels.pipeline', ['size' => 'L'])
        ->assertSee('Winter shelter repairs')
        ->assertSee('Caritas Poland')
        ->assertDontSee(__('desk.no_donor_yet'));
});

test('the donors panel lists only donors with a proposal written for them, counting those proposals', function () {
    $active = Donor::factory()->create(['name' => 'Mennonite Central Committee']);
    Donor::factory()->create(['name' => 'Dormant Foundation']);
    Proposal::factory()->count(2)->create(['donor_id' => $active->id]);

    Livewire::actingAs(User::factory()->role('General Manager')->create())->test('desk.panels.donors', ['size' => 'L'])
        ->assertSee('Mennonite Central Committee')
        ->assertSee(trans_choice('desk.proposals_count', 2, ['count' => 2]))
        ->assertDontSee('Dormant Foundation');
});

test('the pipeline filters by status from its popup, names the donor, and hides money from non-money viewers', function () {
    $donor = Donor::factory()->create(['name' => 'Aurora Foundation']);
    Proposal::factory()->create(['name' => 'Wells for Idlib', 'donor_id' => $donor->id, 'status' => ProposalStatus::ConceptNoteReview, 'requested_budget' => 250000, 'requested_currency' => 'USD']);
    Proposal::factory()->create(['name' => 'School Meals', 'status' => ProposalStatus::Approved]);

    Livewire::actingAs(User::factory()->role('Super Admin')->create())->test('desk.panels.pipeline', ['size' => 'W'])
        ->assertSee(['Wells for Idlib', 'Aurora Foundation', '$250,000', 'School Meals'])
        ->set('status', ProposalStatus::Approved->value)
        ->assertSee('School Meals')
        ->assertDontSee('Wells for Idlib');

    $this->seed(RolesAndPermissionsSeeder::class);
    $fundraiser = User::factory()->create();
    $fundraiser->givePermissionTo('proposals.view');

    Livewire::actingAs($fundraiser)->test('desk.panels.pipeline', ['size' => 'W'])
        ->assertSee('Wells for Idlib')
        ->assertDontSee('$250,000');
});

test('funding position sums each agreement in its own currency, filters by status and stays hidden from non-money viewers', function () {
    $paid = DonorProposal::factory()->create(['budget' => 300000, 'currency' => 'EUR']);
    TransfersTracking::factory()->received()->create(['donor_proposal_id' => $paid->id, 'payment_amount' => 120000, 'amount_received' => 120000, 'net_amount_received' => 120000, 'amount_received_currency' => 'EUR', 'amount_transfered_currency' => 'EUR', 'scheduled_date' => '2026-06-01']);
    TransfersTracking::factory()->received()->create(['donor_proposal_id' => $paid->id, 'payment_amount' => 5000, 'amount_received' => 5000, 'net_amount_received' => 5000, 'amount_received_currency' => 'USD', 'scheduled_date' => '2026-06-02']);
    $late = DonorProposal::factory()->create(['budget' => 50000, 'currency' => 'USD']);
    TransfersTracking::factory()->create(['donor_proposal_id' => $late->id, 'payment_amount' => 10000, 'scheduled_date' => '2026-09-01', 'transfer_date' => null, 'ar_status' => ArStatus::Pending]);

    $card = Livewire::actingAs(User::factory()->role('Super Admin')->create())->test('desk.panels.money', ['size' => 'L']);
    $rows = $card->instance()->rows->keyBy(fn (array $row): int => $row['agreement']->id);

    expect($rows[$paid->id])->toMatchArray(['received' => 120000.0, 'committed' => 300000.0, 'status' => 'partly'])
        ->and($rows[$late->id]['status'])->toBe('overdue');

    $card->set('facets', ['status' => __('desk.funding_status.overdue')])
        ->assertSee(route('funding-agreements.show', $late), false)
        ->assertDontSee(route('funding-agreements.show', $paid), false);

    expect(Livewire::actingAs(userWithRole('Team Member', insertHrEmployee()))->test('desk.panels.money', ['size' => 'L'])->instance()->rows)->toBeEmpty();
});

test('donor reporting lists overdue first, one row per regenerated report, and filters by state', function () {
    $agreement = DonorProposal::factory()->create();
    DonorReport::factory()->create(['donor_proposal_id' => $agreement->id, 'title' => 'Due later', 'due_on' => '2026-10-20']);
    DonorReport::factory()->create(['donor_proposal_id' => $agreement->id, 'title' => 'Overdue one', 'due_on' => '2026-09-01']);
    $old = DonorReport::factory()->create(['donor_proposal_id' => $agreement->id, 'title' => 'Quarter v1', 'due_on' => '2026-09-25', 'period_start' => '2026-04-01', 'period_end' => '2026-06-30', 'version' => 1]);
    DonorReport::factory()->create(['donor_proposal_id' => $agreement->id, 'title' => 'Quarter v2', 'due_on' => '2026-09-25', 'type' => $old->type, 'period_start' => '2026-04-01', 'period_end' => '2026-06-30', 'version' => 2]);

    $card = Livewire::actingAs(userWithRole('Financial'))->test('desk.panels.duties', ['size' => 'W']);

    expect($card->instance()->rows->pluck('title')->all())->toBe(['Overdue one', 'Quarter v2', 'Due later']);

    $card->set('facets', ['status' => __('desk.donor_report_state.overdue')])
        ->assertSee('Overdue one')
        ->assertDontSee('Due later');
});

test('donors show a proposal status strip and filter by where their newest proposal stands', function () {
    $active = Donor::factory()->create(['name' => 'Aurora Foundation']);
    $quiet = Donor::factory()->create(['name' => 'Cedar Trust']);
    Proposal::factory()->create(['donor_id' => $active->id, 'status' => ProposalStatus::ConceptNoteReview]);
    Proposal::factory()->create(['donor_id' => $quiet->id, 'status' => ProposalStatus::Rejected]);

    Livewire::actingAs(User::factory()->role('Super Admin')->create())->test('desk.panels.donors', ['size' => 'L'])
        ->assertSeeHtml('class="dk-dot-act"')
        ->assertSeeHtml('class="dk-dot-bad"')
        ->set('facets', ['status' => __('desk.donor_strip.bad')])
        ->assertSee('Cedar Trust')
        ->assertDontSee('Aurora Foundation');
});

test('each project lens shows its own line: money counts only its currency, results add targets, dates count days left', function () {
    $proposal = Proposal::factory()->create(['status' => ProposalStatus::Active]);
    $row = placeRowFrom(['name' => 'Aleppo Wells', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'], null, $proposal);
    $agreement = DonorProposal::factory()->create(['proposal_id' => $proposal->id, 'budget' => 100000, 'currency' => 'EUR']);
    TransfersTracking::factory()->received()->create(['donor_proposal_id' => $agreement->id, 'payment_amount' => 40000, 'amount_received' => 40000, 'net_amount_received' => 40000, 'amount_transfered_currency' => 'EUR', 'amount_received_currency' => 'EUR', 'scheduled_date' => '2026-03-01']);
    TransfersTracking::factory()->received()->create(['donor_proposal_id' => $agreement->id, 'payment_amount' => 9000, 'amount_received' => 9000, 'net_amount_received' => 9000, 'amount_transfered_currency' => 'EUR', 'amount_received_currency' => 'USD', 'scheduled_date' => '2026-04-01']);
    reportAtRow($row, ['period' => '2026-08-01', 'status' => MonthlyReportStatus::Validated]);
    reportAtRow($row, ['period' => '2026-09-01']);

    $panel = Livewire::actingAs(User::factory()->role('Super Admin')->create())->test('desk.panels.projects', ['size' => 'S'])->call('setScope', 'all');
    $line = $panel->instance()->lines[$row->id];

    expect($line['money'])->toMatchArray(['currency' => 'EUR', 'committed' => 100000.0, 'received' => 40000.0])
        ->and($line['results'])->toMatchArray(['validated' => 1, 'total' => 1]);

    $panel->call('setLens', 'results')->assertSee(__('desk.targets_on_pace'))
        ->call('setLens', 'dates')->assertSee(trans_choice('desk.days_left', 107, ['count' => 107]))
        ->call('setLens', 'money')->assertSee('€40,000');
})->skip('Removed with the project page (spec 2026-12-09): the desk\'s Every project and Project flow cards are deleted (decision 3)');

test('report templates status lists funded centers missing a template first, then pending, then approved', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    // Y-16 (D-93, D-75): one line per place, and a template reaches a place
    // by matching it, so each place sits in a city of its own here.
    $place = function (string $name, ?string $state, array $facts = [], ?Proposal $proposal = null): ProposalLocation {
        $city = insertHrCity($name.' City');

        return placeRowFrom([
            'name' => $name,
            'city_id' => $city,
            'center_id' => insertHrCenter($city, $name.' Center'),
            ...$facts,
        ], $state, $proposal);
    };

    $missing = $place('No Template Yet', 'active');
    $pending = $place('Pending One', 'active');
    $approved = $place('Approved One', 'approved');
    ReportTemplate::factory()->forPlace($pending->place(), $pending->proposal)->create(['status' => ReportTemplateStatus::Pending]);
    ReportTemplate::factory()->forPlace($approved->place(), $approved->proposal)->create(['status' => ReportTemplateStatus::Confirmed]);
    // Spec 2026-12-09 §6.2: a stopped center, one whose responsible has not
    // accepted it and one whose proposal the donor has not approved are left out.
    $place('Stopped Long Ago', 'stopped', ['stopped_on' => '2026-06-30']);
    $place('Not Accepted Yet', null);
    $place('Still A Draft', 'approved', [], Proposal::factory()->create(['name' => 'Still A Draft', 'status' => ProposalStatus::ConceptNote]));

    $card = Livewire::actingAs(mealManager())->test('desk.panels.templates', ['size' => 'M']);

    expect($card->instance()->rows->map(fn (array $row): array => [$row['row']->headline(), $row['state']])->all())->toBe([
        ['No Template Yet', 'missing'], ['Pending One', 'pending'], ['Approved One', 'approved'],
    ]);
    $card->assertSee(__('desk.template_action.missing'))
        ->assertDontSee('Stopped Long Ago')
        ->assertDontSee('Not Accepted Yet')
        ->assertDontSee('Still A Draft');
});

test('Create on a center with no template pre-fills it and opens its report template; Review and Open link to it', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $pendingCity = insertHrCity('Pending City');
    $pendingRow = placeRowFrom(['name' => 'Pending One', 'city_id' => $pendingCity, 'center_id' => insertHrCenter($pendingCity, 'Pending Center')], 'active');
    $pendingTemplate = ReportTemplate::factory()->forPlace($pendingRow->place(), $pendingRow->proposal)->create(['status' => ReportTemplateStatus::Pending]);
    $proposal = Proposal::factory()->create(['name' => 'Ready To Plan', 'status' => ProposalStatus::Approved, 'actual_date_begin' => '2026-11-15', 'actual_date_end' => '2027-10-20']);
    // The panel lists centers still ahead: one waiting for its template counts.
    $row = placeRowFrom(['start_date' => '2026-11-01', 'end_date' => '2027-10-31', 'target_beneficiaries' => 120], 'approved', $proposal);
    $output = Result::factory()->create(['type' => ResultType::Output, 'program_id' => $row->program_id, 'proposal_id' => $proposal->id]);
    $indicator = Indicator::factory()->create(['result_id' => $output->id, 'library_indicator_id' => LibraryIndicator::factory()->create()->id]);
    PlanIndicator::factory()->forProposal($proposal)->create(['indicator_id' => $indicator->id, 'proposal_location_id' => $row->id]);

    Livewire::actingAs(mealManager())->test('desk.panels.templates', ['size' => 'L'])
        ->assertSeeHtml('data-template-create="'.$row->id.'"')
        ->assertSeeHtml(e(route('report-templates.show', $pendingTemplate)))
        ->call('createTemplate', $row->id)
        ->assertRedirect(route('report-templates.show', templatesOfRow($row)->sole()));

    expect(templatesOfRow($row)->value('status'))->toBe(ReportTemplateStatus::Pending);
});

test('Create on a place with nothing to plan makes no template and stays on the desk', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $row = placeRowFrom(['name' => 'No Targets Yet'], 'active');

    Livewire::actingAs(mealManager())->test('desk.panels.templates', ['size' => 'L'])
        ->call('createTemplate', $row->id)
        ->assertNoRedirect();

    expect(ReportTemplate::query()->where('city_id', $row->city_id)->where('program_id', $row->program_id)->exists())->toBeFalse();
});

test('someone who does not manage report templates cannot create one from the panel', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $row = placeRowFrom([], 'active');

    Livewire::actingAs(User::factory()->role('Team Member')->create())->test('desk.panels.templates', ['size' => 'L'])
        ->call('createTemplate', $row->id)
        ->assertForbidden();
});

test('transfers switch view from the filter popup, and a bad value falls back to what is still to arrive', function () {
    $late = TransfersTracking::factory()->create(['payment_amount' => 77777, 'scheduled_date' => '2026-09-01', 'transfer_date' => null, 'ar_status' => ArStatus::Pending]);
    TransfersTracking::factory()->create(['payment_amount' => 33333, 'scheduled_date' => '2026-10-01', 'transfer_date' => null, 'ar_status' => ArStatus::Pending]);

    Livewire::actingAs(User::factory()->role('Super Admin')->create())->test('desk.panels.transfers', ['size' => 'S'])
        ->assertSee(['77,777', '33,333'])
        ->set('filter', 'late')
        ->assertSee('77,777')
        ->assertDontSee('33,333')
        ->set('filter', 'nonsense')
        ->assertSet('filter', 'all');
});
