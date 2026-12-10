<?php

use App\Enums\LocationState;
use App\Enums\MediaCollection;
use App\Enums\TaskStatus;
use App\Models\Media;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\Risk;
use App\Models\Sector;
use App\Models\Task;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-06-15');
    $this->proposal = Proposal::factory()->running()->create([
        'planned_date_begin' => '2026-01-01',
        'planned_date_end' => '2026-12-31',
    ]);
    $this->manager = User::factory()->role('Managers')->create();
});

/**
 * The proposal page as $user, with the Centers section open.
 *
 * @param  array<string, string>  $query
 */
function centersSection(?User $user = null, array $query = ['ptab' => 'centers']): Testable
{
    return Livewire::actingAs($user ?? test()->manager)->withQueryParams($query)->test('pages::proposals.show', ['proposal' => test()->proposal]);
}

/**
 * A center of the test proposal in one of the factory states.
 *
 * @param  array<string, mixed>  $attributes
 */
function sectionCenter(string $state, array $attributes = [], int $hrCenters = 0): ProposalLocation
{
    $factory = ProposalLocation::factory()->{$state}();

    if ($hrCenters > 0) {
        $factory = $factory->withCenters($hrCenters);
    } else {
        $factory = $factory->cityWide();
    }

    return $factory->create(['proposal_id' => test()->proposal->id, ...$attributes]);
}

test('each center is a card with one state word and an icon, running first, waiting next, stopped last', function () {
    $stopped = sectionCenter('active', ['stopped_on' => '2026-05-01', 'stopped_reason' => 'Closed by HR']);
    $waitingTemplate = sectionCenter('approved');
    $running = sectionCenter('active', hrCenters: 1);
    $waitingResponsible = sectionCenter('complete');

    $page = centersSection()
        ->assertSeeHtmlInOrder([
            'id="center-'.$running->id.'"',
            'data-center-state="'.LocationState::Running->value.'"',
        ])
        ->assertSeeHtml('data-center-state="'.LocationState::WaitingForTemplate->value.'"')
        ->assertSeeHtml('data-center-state="'.LocationState::WaitingForResponsible->value.'"')
        ->assertSeeHtml('data-center-state="'.LocationState::Stopped->value.'"')
        ->assertSee(LocationState::Running->label())
        ->assertSee(LocationState::WaitingForTemplate->label())
        ->assertSee(LocationState::Stopped->label())
        ->assertSee('Closed by HR');

    $order = array_column($page->instance()->centerCards, 'id');

    expect($order[0])->toBe($running->id)
        ->and(array_slice($order, 1, 2))->toEqualCanonicalizing([$waitingTemplate->id, $waitingResponsible->id])
        ->and($order[3])->toBe($stopped->id)
        ->and($page->html())->toMatch('/id="center-'.$stopped->id.'"\s+class="[^"]*opacity-70/')
        ->and($page->html())->not->toMatch('/id="center-'.$running->id.'"\s+class="[^"]*opacity-70/');
});

test('the folded summary counts the centers and the stopped ones', function () {
    sectionCenter('active', hrCenters: 1);
    sectionCenter('active');
    sectionCenter('active', ['stopped_on' => '2026-05-01', 'stopped_reason' => 'Closed']);

    $centers = collect(centersSection(query: [])->instance()->sections)->firstWhere('key', 'centers');

    expect($centers['summary'])->toBe('3 centers · 1 stopped');
});

test('a card shows its responsible and answer, beneficiaries, working week and sectors', function () {
    $sector = Sector::factory()->create(['name_en' => 'Education', 'name_ar' => 'تعليم']);
    $row = sectionCenter('active', ['working_days' => [7, 1, 2, 3, 4]], hrCenters: 1);
    $row->sectors()->attach($sector->id);

    centersSection()
        ->assertSeeHtml('data-center-responsible')
        ->assertSee('accepted')
        ->assertSee('400 beneficiaries')
        ->assertSee('100 men · 100 women · 100 boys · 100 girls')
        ->assertSee('Sun – Thu')
        ->assertSee('Education');
});

test('each HR center of a card has its own dates and its own stop', function () {
    $row = sectionCenter('active', hrCenters: 2);
    [$first, $second] = $row->centerIds();
    $row->centers()->where('center_id', $second)->update(['joined_on' => '2026-03-05', 'stopped_on' => '2026-05-31', 'stopped_reason' => 'Moved']);

    centersSection()
        ->assertSeeHtml('data-test="stop-center-'.$row->id.'-'.$first.'"')
        ->assertSeeHtml('data-test="restart-center-'.$row->id.'-'.$second.'"')
        ->assertSee('Joined Mar 5, 2026')
        ->assertSee('Stopped May 31, 2026')
        ->assertDontSeeHtml('data-test="stop-center-'.$row->id.'"');
});

test('the counts read the tasks, files, risks, targets and reports of each center', function () {
    $row = sectionCenter('active', hrCenters: 1);
    $other = sectionCenter('active', hrCenters: 1);
    Task::factory()->create(['source_type' => 'proposal_location', 'source_id' => $row->id, 'status' => TaskStatus::Todo, 'title' => 'Open the hall']);
    Task::factory()->create(['source_type' => 'proposal_location', 'source_id' => $row->id, 'status' => TaskStatus::Done]);
    Task::factory()->create(['source_type' => 'proposal_location', 'source_id' => $other->id, 'status' => TaskStatus::Todo]);
    insertMedia('proposal_location', $row->id, $this->manager->id);
    Risk::factory()->create(['proposal_location_id' => $row->id]);
    $target = insertPlanIndicator(insertIndicator(insertResult()), 'proposal', $this->proposal->id, $row->id);
    insertReport($target, $this->manager->id);

    $card = collect(centersSection()->instance()->centerCards)->firstWhere('id', $row->id);

    expect($card['openTasks'])->toBe(1)
        ->and($card['tasks'])->toHaveCount(2)
        ->and($card['files'])->toBe(1)
        ->and($card['risks'])->toBe(1)
        ->and($card['targets'])->toBe(1)
        ->and($card['reports'])->toBe(1);

    centersSection()
        ->assertSee('1 open / 2')
        ->assertSee('Open the hall')
        ->assertSeeHtml('href="'.e(route('risks.index', ['location' => $row->id])).'"');
});

test('the tasks fold keeps the task visibility rules', function () {
    $row = sectionCenter('active', hrCenters: 1);
    Task::factory()->create(['source_type' => 'proposal_location', 'source_id' => $row->id, 'title' => 'Hidden from a team member']);
    $teamMember = User::factory()->role('Team Member')->create();

    $card = collect(centersSection($teamMember)->instance()->centerCards)->firstWhere('id', $row->id);

    expect($card['tasks'])->toBeEmpty();
    centersSection($teamMember)->assertDontSee('Hidden from a team member');
    centersSection()->assertSee('Hidden from a team member');
});

test('centers links and old projects links open the centers section with the card in view', function (array $query) {
    $row = sectionCenter('active', hrCenters: 1);

    centersSection(query: $query)
        ->assertSet('openSections', fn (array $open): bool => in_array('centers', $open, true))
        ->assertSeeHtml('id="center-'.$row->id.'"');
})->with([
    'ptab' => [['ptab' => 'centers']],
    'tab' => [['tab' => 'centers']],
    'old tab' => [['tab' => 'projects']],
    'old ptab' => [['ptab' => 'projects']],
]);

test('setting an old projects tab opens the centers section', function () {
    centersSection(query: [])
        ->call('closeAllSections')
        ->set('tab', 'projects')
        ->assertSet('tab', 'centers')
        ->assertSet('openSections', ['centers']);
});

test('a center anchor opens the section and flashes that card, never another proposal\'s', function () {
    $row = sectionCenter('active', hrCenters: 1);
    $stranger = ProposalLocation::factory()->active()->withCenters()->create();

    centersSection(query: [])
        ->call('closeAllSections')
        ->call('openCenter', $stranger->id)
        ->assertSet('openSections', [])
        ->assertNotDispatched('pp-flash')
        ->call('openCenter', $row->id)
        ->assertSet('openSections', ['centers'])
        ->assertDispatched('pp-flash', target: 'center-'.$row->id)
        ->assertSeeHtml('id="center-'.$row->id.'"');
});

test('the query count stays flat as centers grow', function () {
    $count = function (): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        centersSection()->assertSeeHtml('data-centers');

        return $queries;
    };

    sectionCenter('active', hrCenters: 1);
    sectionCenter('approved');
    $count();
    $few = $count();

    foreach (range(1, 18) as $index) {
        sectionCenter($index % 2 === 0 ? 'active' : 'approved', hrCenters: $index % 3 === 0 ? 0 : 1);
    }

    $count();
    $many = $count();

    expect($this->proposal->locations()->count())->toBe(20)
        ->and($many)->toBeLessThanOrEqual($few + 2);
});

test('the section reads in arabic', function () {
    sectionCenter('active', hrCenters: 1);
    app()->setLocale('ar');

    centersSection()
        ->assertSee(__('centers.section.title'))
        ->assertSee(__('enums.location_state.running'))
        ->assertSee(__('centers.card.files'))
        ->assertDontSee('Running');
});

test('a viewer without center rights sees no edit or stop', function () {
    $row = sectionCenter('active', hrCenters: 1);

    centersSection(User::factory()->role('Team Member')->create())
        ->assertSeeHtml('id="center-'.$row->id.'"')
        ->assertDontSeeHtml('data-test="edit-center-'.$row->id.'"')
        ->assertDontSeeHtml('data-test="stop-center-'.$row->id);
});

test('edit changes the joined date, the working days and the sectors only', function () {
    $sector = Sector::factory()->create();
    $row = sectionCenter('active');

    centersSection()
        ->call('openCenterEdit', $row->id)
        ->assertSet('showCenterEdit', true)
        ->set('joinedOn', '2026-02-01')
        ->set('workingDays', ['7', '1', '2', '3', '4'])
        ->set('sectorIds', [(string) $sector->id])
        ->call('saveCenterEdit')
        ->assertHasNoErrors()
        ->assertSet('showCenterEdit', false);

    $row->refresh();

    expect($row->joined_on->toDateString())->toBe('2026-02-01')
        ->and($row->working_days)->toBe([1, 2, 3, 4, 7])
        ->and($row->sectors()->pluck('sectors.id')->all())->toBe([$sector->id])
        ->and($row->target_beneficiaries)->toBe(400);
});

test('edit sets the joined date of each HR center and refuses one outside the proposal', function () {
    $row = sectionCenter('active', hrCenters: 2);
    [$first, $second] = $row->centerIds();

    centersSection()
        ->call('openCenterEdit', $row->id)
        ->set("centerJoinedOn.{$first}", '2025-12-01')
        ->call('saveCenterEdit')
        ->assertHasErrors(["centerJoinedOn.{$first}"]);

    centersSection()
        ->call('openCenterEdit', $row->id)
        ->set("centerJoinedOn.{$second}", '2026-04-01')
        ->call('saveCenterEdit')
        ->assertHasNoErrors();

    expect($row->centers()->where('center_id', $second)->value('joined_on')?->toDateString())->toBe('2026-04-01')
        ->and($row->centers()->where('center_id', $first)->value('joined_on'))->toBeNull()
        ->and($row->fresh()->joined_on)->toBeNull();
});

test('edit and stop never reach a center of another proposal', function () {
    $stranger = ProposalLocation::factory()->active()->withCenters()->create();

    centersSection()->call('openCenterEdit', $stranger->id)->assertNotFound();
    centersSection()->call('openCenterStop', $stranger->id, $stranger->centerIds()[0])->assertNotFound();
});

test('the program manager stops one HR center from the card', function () {
    $employee = insertHrEmployee();
    $program = Program::factory()->create(['manager_id' => $employee]);
    $row = sectionCenter('active', ['program_id' => $program->id], hrCenters: 2);
    [$first, $second] = $row->centerIds();

    centersSection(userWithRole('Team Member', $employee))
        ->call('openCenterStop', $row->id, $first)
        ->assertSet('showCenterStop', true)
        ->set('stopOn', '2026-06-01')
        ->set('stopReason', 'Closed by HR')
        ->call('saveCenterStop')
        ->assertHasNoErrors()
        ->assertSet('showCenterStop', false);

    expect($row->centers()->where('center_id', $first)->value('stopped_reason'))->toBe('Closed by HR')
        ->and($row->centers()->where('center_id', $second)->value('stopped_on'))->toBeNull()
        ->and($row->fresh()->state())->toBe(LocationState::Running);
});

test('a responsible opens the decline dialog from a notification link, nobody else does', function () {
    $employee = insertHrEmployee();
    $row = sectionCenter('complete', ['responsible_employee_id' => $employee], hrCenters: 1);
    $other = sectionCenter('complete', hrCenters: 1);
    $responsible = userWithRole('Team Member', $employee);

    centersSection($responsible, ['respond' => 'reject', 'center' => (string) $row->id])
        ->assertSet('showPlaceDecline', true)
        ->assertSet('decliningPlaceId', $row->id)
        ->assertSet('respond', '')
        ->set('placeDeclineNote', 'I do not run this center any more.')
        ->call('declinePlaceAssignment')
        ->assertHasNoErrors()
        ->assertSet('showPlaceDecline', false);

    expect($row->fresh()->isOwnerRejected())->toBeTrue();

    centersSection($responsible, ['respond' => 'reject', 'center' => (string) $other->id])
        ->assertSet('showPlaceDecline', false);
    centersSection(query: ['respond' => 'reject', 'center' => (string) $row->id])
        ->assertSet('showPlaceDecline', false);
});

test('a center\'s files are listed read-only in documents and download through their own proposal only', function () {
    Storage::fake('local');
    $row = sectionCenter('active', hrCenters: 1);
    $photo = Media::factory()->create(['mediable_type' => 'proposal_location', 'mediable_id' => $row->id, 'collection' => MediaCollection::Photo, 'original_name' => 'site.jpg', 'disk' => 'local']);
    Storage::disk('local')->put($photo->path, 'content');
    $other = Proposal::factory()->running()->create();

    centersSection(query: ['ptab' => 'documents'])
        ->assertSeeHtml('data-center-files-of="'.$row->id.'"')
        ->assertSee('site.jpg')
        ->assertDontSeeHtml('data-test="edit-file-'.$photo->id.'"');

    $this->actingAs($this->manager)->get(route('proposals.files.download', [$this->proposal, $photo]))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->actingAs($this->manager)->get(route('proposals.files.download', [$other, $photo]))->assertNotFound();
});

test('a center\'s planned stop in coming up opens its card on this page instead of navigating', function () {
    $row = sectionCenter('active', ['stopped_on' => '2026-07-01', 'stopped_reason' => 'Lease ends']);

    centersSection(query: ['ptab' => 'deadlines'])
        ->assertSeeHtml('data-center-link="'.$row->id.'"')
        ->assertSeeHtml('wire:click.prevent="openCenter('.$row->id.')"')
        ->assertSeeHtml('x-on:hashchange.window="openCenterFromHash()"');
});

test('the files count opens documents with that center\'s files in view', function () {
    $row = sectionCenter('active', hrCenters: 1);
    $empty = sectionCenter('active', hrCenters: 1);
    $stranger = ProposalLocation::factory()->active()->withCenters()->create();
    insertMedia('proposal_location', $row->id, $this->manager->id);

    centersSection()
        ->assertSeeHtml('wire:click="openCenterFiles('.$row->id.')"')
        ->call('openCenterFiles', $stranger->id)
        ->assertNotDispatched('pp-flash')
        ->call('openCenterFiles', $row->id)
        ->assertSet('openSections', fn (array $open): bool => in_array('docs', $open, true))
        ->assertDispatched('pp-flash', target: 'center-files-'.$row->id)
        ->assertSeeHtml('id="center-files-'.$row->id.'"')
        ->call('openCenterFiles', $empty->id)
        ->assertDispatched('pp-flash', target: 'sec-docs');
});

test('a responsible is asked only about centers that are still open', function () {
    $employee = insertHrEmployee();
    $open = sectionCenter('complete', ['responsible_employee_id' => $employee]);
    $stopped = sectionCenter('complete', ['responsible_employee_id' => $employee, 'stopped_on' => '2026-05-01', 'stopped_reason' => 'Closed by HR']);
    $responsible = userWithRole('Team Member', $employee);

    $asked = centersSection($responsible)->instance()->myPlaceAssignments->map(fn (array $item): int => $item['row']->id)->all();

    expect($asked)->toBe([$open->id])
        ->and($open->fresh()->ownerAssignment->seen_at)->not->toBeNull()
        ->and($stopped->fresh()->ownerAssignment->seen_at)->toBeNull();

    centersSection($responsible, ['respond' => 'reject', 'center' => (string) $stopped->id])
        ->assertSet('showPlaceDecline', false);
});

test('a center file previews under its center, not the proposal name', function () {
    $row = sectionCenter('active', hrCenters: 1);
    $photo = Media::factory()->create(['mediable_type' => 'proposal_location', 'mediable_id' => $row->id, 'collection' => MediaCollection::Photo, 'original_name' => 'site.jpg']);

    centersSection(query: ['ptab' => 'documents'])
        ->call('openPreview', $photo->id)
        ->assertSet('previewingFileId', $photo->id)
        ->assertSee(MediaCollection::Photo->label().' · '.$row->fresh()->label())
        ->assertDontSee(MediaCollection::Photo->label().' · '.$this->proposal->name);
});
