<?php

use App\Enums\IndicatorMeasure;
use App\Enums\Period;
use App\Enums\ResultType;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\Result;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
| The logframe's "Centre targets" dialog: one number per location row of the
| proposal (Y-10, D-91), never per project. A row is named by its city,
| program and centres, or field work; a row still waiting for its program is
| left out. Saving goes through SaveProposalTargetsGrid with `location_id`.
*/

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->meal = mealManager();

    $program = Program::factory()->create();
    $this->proposal = Proposal::factory()->create();

    // Y-18: one number per location row of the proposal (D-93), not per project.
    $cityId = insertHrCity('Idlib', 'إدلب');
    $this->sarmada = ProposalLocation::factory()->create(['proposal_id' => $this->proposal->id, 'city_id' => $cityId, 'program_id' => $program->id, 'sort' => 0]);
    $this->sarmada->centers()->create(['center_id' => insertHrCenter($cityId, 'Hope Center Sarmada', 'مركز الأمل سرمدا')]);
    $this->field = ProposalLocation::factory()->cityWide()->create(['proposal_id' => $this->proposal->id, 'city_id' => insertHrCity('Latakia', 'اللاذقية'), 'program_id' => $program->id, 'sort' => 1]);
    $this->waiting = ProposalLocation::factory()->create(['proposal_id' => $this->proposal->id, 'city_id' => insertHrCity('Homs', 'حمص'), 'program_id' => null, 'sort' => 2]);

    $output = Result::factory()->create(['type' => ResultType::Output, 'program_id' => $program->id, 'proposal_id' => $this->proposal->id]);
    $entry = LibraryIndicator::factory()->create(['measure' => IndicatorMeasure::Numeric, 'program_id' => $program->id]);
    $this->indicator = Indicator::factory()->create(['result_id' => $output->id, 'library_indicator_id' => $entry->id, 'code' => $entry->code, 'measure' => IndicatorMeasure::Numeric, 'target' => 100, 'frequency' => Period::Quarterly]);
});

function centreTargetsBox(User $user): Testable
{
    return Livewire::actingAs($user)->test('proposals.logframe', ['proposalId' => test()->proposal->id]);
}

test('an indicator not linked to the library still takes numbers, and saving links it', function () {
    $this->indicator->update(['library_indicator_id' => null, 'code' => null]);

    centreTargetsBox($this->meal)->call('openCentreTargets', $this->indicator->id)
        ->assertDontSeeHtml('data-test="centre-targets-not-linked"')
        ->assertSeeHtml('data-test="centre-targets-links-library"')
        ->assertSeeHtml('data-test="centre-target-'.$this->sarmada->id.'"')
        ->set("centreTargets.{$this->sarmada->id}", '30')
        ->call('saveCentreTargets')
        ->assertHasNoErrors();

    expect($this->indicator->refresh()->library_indicator_id)->not->toBeNull()
        ->and(PlanIndicator::query()->where('indicator_id', $this->indicator->id)->where('proposal_location_id', $this->sarmada->id)->exists())->toBeTrue();
});

test('without indicators.create an unlinked indicator says so instead of offering numbers', function () {
    $this->indicator->update(['library_indicator_id' => null, 'code' => null]);
    Role::findByName('MEAL')->revokePermissionTo('indicators.create');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    centreTargetsBox($this->meal)->call('openCentreTargets', $this->indicator->id)
        ->assertSeeHtml('data-test="centre-targets-not-linked"')
        ->assertDontSeeHtml('data-test="centre-target-'.$this->sarmada->id.'"');
});

test('the dialog lists each location with its program by centre or field work, under one period, with no project', function () {
    $box = centreTargetsBox($this->meal)->call('openCentreTargets', $this->indicator->id)
        ->assertSet('showCentreTargetsModal', true)
        ->assertSet('centreTargetsPeriod', 'quarterly')
        ->assertSee('Hope Center Sarmada')
        ->assertSee(__('targets.column_field_work'))
        ->assertSee(__('proposals.framework.not_committed'))
        ->assertDontSeeHtml('data-test="centre-targets-none"');

    expect(array_column($box->instance()->centreTargetRows, 'locationId'))->toBe([$this->sarmada->id, $this->field->id]);
});

test('a proposal with no location that has its program says so', function () {
    ProposalLocation::query()->whereKey([$this->sarmada->id, $this->field->id])->delete();

    centreTargetsBox($this->meal)->call('openCentreTargets', $this->indicator->id)
        ->assertSeeHtml('data-test="centre-targets-none"')
        ->assertSee(__('proposals.framework.centre_targets_no_locations'));
});

test('saving writes one target per location with its place and period, and the framework shows them', function () {
    centreTargetsBox($this->meal)->call('openCentreTargets', $this->indicator->id)
        ->set('centreTargetsPeriod', 'monthly')
        ->set("centreTargets.{$this->sarmada->id}", '60')
        ->set("centreTargets.{$this->field->id}", '40')
        ->call('saveCentreTargets')
        ->assertHasNoErrors()
        ->assertSet('showCentreTargetsModal', false);

    $saved = PlanIndicator::query()->where('source_type', 'proposal')->where('source_id', $this->proposal->id)->where('indicator_id', $this->indicator->id)->get()->keyBy('proposal_location_id');

    expect((float) $saved[$this->sarmada->id]->target)->toBe(60.0)
        ->and($saved[$this->sarmada->id]->period)->toBe(Period::Monthly)
        ->and($saved[$this->sarmada->id]->center_id)->toBe($this->sarmada->centerIds()[0])
        ->and((float) $saved[$this->field->id]->target)->toBe(40.0)
        ->and($saved[$this->field->id]->city_wide)->toBeTrue();

    centreTargetsBox($this->meal)->set('layers.targets', true)->call('openAll')
        ->assertSee('Hope Center Sarmada')
        ->assertSee(__('targets.column_field_work'))
        ->assertDontSee(__('proposals.framework.no_centre_targets'));
});

test('clearing a number removes that location target and leaves the others', function () {
    centreTargetsBox($this->meal)->call('openCentreTargets', $this->indicator->id)
        ->set("centreTargets.{$this->sarmada->id}", '60')
        ->set("centreTargets.{$this->field->id}", '40')
        ->call('saveCentreTargets');

    centreTargetsBox($this->meal)->call('openCentreTargets', $this->indicator->id)
        ->assertSet("centreTargets.{$this->sarmada->id}", '60')
        ->set("centreTargets.{$this->field->id}", '')
        ->call('saveCentreTargets')
        ->assertHasNoErrors();

    expect(PlanIndicator::query()->where('source_id', $this->proposal->id)->where('indicator_id', $this->indicator->id)->pluck('proposal_location_id')->all())->toBe([$this->sarmada->id]);
});

test('a percent target above 100 is refused on its own location', function () {
    $this->indicator->update(['measure' => IndicatorMeasure::Percentage]);
    $this->indicator->libraryIndicator?->update(['measure' => IndicatorMeasure::Percentage]);

    centreTargetsBox($this->meal)->call('openCentreTargets', $this->indicator->id)
        ->assertSee(__('proposals.framework.centre_sum_percent'))
        ->set("centreTargets.{$this->sarmada->id}", '150')
        ->call('saveCentreTargets')
        ->assertHasErrors("centreTargets.{$this->sarmada->id}");

    expect(PlanIndicator::query()->where('source_id', $this->proposal->id)->exists())->toBeFalse();
});

test('someone without targets.update gets no link and is refused by the server', function () {
    $viewer = User::factory()->role('Public Relations Manager')->create();

    centreTargetsBox($viewer)
        ->set('layers.targets', true)
        ->assertDontSeeHtml('data-test="edit-centre-targets-'.$this->indicator->id.'"');

    centreTargetsBox($viewer)->call('openCentreTargets', $this->indicator->id)->assertForbidden();

    centreTargetsBox($this->meal)
        ->set('layers.targets', true)
        ->call('openAll')
        ->assertSeeHtml('data-test="edit-centre-targets-'.$this->indicator->id.'"');
});
