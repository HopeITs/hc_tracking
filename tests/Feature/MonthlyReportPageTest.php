<?php

use App\Actions\MonthlyReports\SaveMonthlyReportLines;
use App\Enums\ActivityKind;
use App\Enums\ActivityStatus;
use App\Enums\CollectionFrequency;
use App\Enums\DenominatorBasis;
use App\Enums\DonorAttribution;
use App\Enums\ExtraFieldType;
use App\Enums\IndicatorCollector;
use App\Enums\IndicatorMeasure;
use App\Enums\MonthlyReportStatus;
use App\Enums\NarrativeQuestionFrequency;
use App\Enums\ProposalStatus;
use App\Enums\ReopenRequestStatus;
use App\Enums\ReportStatus;
use App\Enums\ResultType;
use App\Models\Activity;
use App\Models\ActivitySchedule;
use App\Models\Donor;
use App\Models\EvidenceType;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportActivityEntry;
use App\Models\MonthlyReportAnswer;
use App\Models\MonthlyReportFile;
use App\Models\MonthlyReportLine;
use App\Models\MonthlyReportLineShare;
use App\Models\MonthlyReportReopenRequest;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\ProjectActivityStatus;
use App\Models\Proposal;
use App\Models\ProposalLocation;
use App\Models\Report;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateField;
use App\Models\ReportTemplateLine;
use App\Models\ReportTemplateQuestion;
use App\Models\Result;
use App\Models\User;
use App\Support\MonthlyReportNames;
use App\Support\Reporting\ReportPlace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| The Monthly Report page (T17B slice 1; contracts §13, §13.1 items 2, 6, 7
| and 9; §11.1; D-07, D-08, D-09a, D-25, D-46, D-48a, D-50). One grid of
| lines that autosaves on blur through SaveMonthlyReportLines, and every
| workflow action through T17A's actions with the status the page rendered.
*/

beforeEach(function () {
    $this->travelTo('2026-11-02 10:00:00');
    $this->city = insertHrCity('Aleppo');
    $this->ownerEmployee = insertHrEmployee(firstNameEn: 'Omar', lastNameEn: 'Owner');
    $this->owner = userWithRole('Public Relations', $this->ownerEmployee);
    $this->officerEmployee = insertHrEmployee(firstNameEn: 'Nour', lastNameEn: 'Officer');
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($this->city)->create(['employee_id' => $this->officerEmployee]));
    $this->officer = userWithRole('MEAL', $this->officerEmployee);
});

/**
 * An active place (Oct – Dec 2026) of the owner in a program of the given
 * attribution mode, with its center not set (Y-18).
 */
function mrsRow(DonorAttribution $attribution = DonorAttribution::Shared): ProposalLocation
{
    return placeRowFrom([
        'name' => 'Hope Center Aleppo',
        'program_id' => Activity::withoutRecording(fn () => Program::factory()->create(['donor_attribution' => $attribution])->id),
        'city_id' => test()->city,
        'center_id' => null,
        'user_id' => test()->ownerEmployee,
        'start_date' => '2026-10-01',
        'end_date' => '2026-12-31',
    ], 'active');
}

/**
 * The template the row's proposal carries, made on first ask. A place whose
 * center is not set matches no other template, so it is found by proposal.
 */
function mrsTemplate(ProposalLocation $row): ReportTemplate
{
    return ReportTemplate::query()->whereHas('proposals', fn ($query) => $query->whereKey($row->proposal_id))->orderBy('id')->first()
        ?? Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->forPlace($row->place(), $row->proposal)->create());
}

function mrsReport(ProposalLocation $row, string $month = '2026-10-01', MonthlyReportStatus $status = MonthlyReportStatus::Draft): MonthlyReport
{
    $templateId = mrsTemplate($row)->id;

    return Activity::withoutRecording(fn (): MonthlyReport => match ($status) {
        MonthlyReportStatus::Draft => MonthlyReport::factory()->create(['report_template_id' => $templateId, 'period' => $month]),
        MonthlyReportStatus::Submitted => MonthlyReport::factory()->submitted()->create(['report_template_id' => $templateId, 'period' => $month, 'submitted_by' => test()->owner->id, 'prepared_by' => test()->owner->id]),
        MonthlyReportStatus::Validated => MonthlyReport::factory()->validated()->create(['report_template_id' => $templateId, 'period' => $month, 'submitted_by' => test()->owner->id, 'prepared_by' => test()->owner->id]),
    });
}

/**
 * A line of the report on a new library entry, with one share per fixed
 * denominator given; each share's target is funded by its own donor.
 *
 * @param  array<string, mixed>  $library
 * @param  list<int|null>  $shareDenominators
 * @param  list<string>  $donorNames
 */
function mrsLine(MonthlyReport $report, array $library = [], array $shareDenominators = [null], ?int $lineDenominator = null, IndicatorCollector $enteredBy = IndicatorCollector::ProjectTeam, array $donorNames = []): MonthlyReportLine
{
    return Activity::withoutRecording(function () use ($report, $library, $shareDenominators, $lineDenominator, $enteredBy, $donorNames): MonthlyReportLine {
        $libraryIndicator = LibraryIndicator::factory()->create($library);
        $line = MonthlyReportLine::factory()->create([
            'monthly_report_id' => $report->id,
            'library_indicator_id' => $libraryIndicator->id,
            'entered_by' => $enteredBy,
            'fixed_denominator' => $lineDenominator,
        ]);

        foreach ($shareDenominators as $index => $denominator) {
            $indicator = Indicator::factory()->create(['library_indicator_id' => $libraryIndicator->id, 'measure' => $libraryIndicator->measure]);
            $proposal = Proposal::factory()->create(isset($donorNames[$index]) ? ['donor_id' => Donor::factory()->create(['name' => $donorNames[$index]])->id] : []);
            $target = PlanIndicator::factory()->forProposal($proposal)->create(['indicator_id' => $indicator->id, 'target' => 120]);
            MonthlyReportLineShare::factory()->create([
                'monthly_report_line_id' => $line->id,
                'plan_indicator_id' => $target->id,
                'fixed_denominator' => $denominator,
            ]);
        }

        return $line->load('shares');
    });
}

function mrsPage(MonthlyReport $report, ?User $as = null): mixed
{
    return Livewire::actingAs($as ?? test()->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $report->fresh()]);
}

function mrsToast(string $text): Closure
{
    return fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === $text;
}

/**
 * A monthly target confirmed on the report's own template (its lines are the
 * template's, Y-03), so building the report's lines adds it as $name.
 */
function mrsConfirmedTemplateLine(ProposalLocation $row, MonthlyReport $report, string $name): void
{
    Activity::withoutRecording(function () use ($row, $report, $name): void {
        $proposal = Proposal::factory()->create(['status' => ProposalStatus::Active, 'actual_date_begin' => '2026-10-01', 'actual_date_end' => '2026-12-31']);
        $proposalRow = placeRowFrom(['program_id' => $row->program_id, 'city_id' => $row->city_id, 'center_id' => null], 'active', $proposal);
        $template = $report->template;
        $template->proposals()->syncWithoutDetaching([$proposal->id => ['joined_at' => now()]]);
        $library = LibraryIndicator::factory()->create(['frequency' => CollectionFrequency::Monthly, 'name_en' => $name]);
        $target = PlanIndicator::factory()->forProposal($proposal)->create([
            'indicator_id' => Indicator::factory()->create(['library_indicator_id' => $library->id])->id,
            'proposal_location_id' => $proposalRow->id,
        ]);
        ReportTemplateLine::factory()->confirmed()->create([
            'report_template_id' => $template->id, 'plan_indicator_id' => $target->id, 'schedule' => 'library_default',
            'effective_from' => '2026-10-01', 'effective_to' => '2026-12-01',
        ])->forceFill(['status' => 'confirmed'])->save();
    });
}

test('guests are redirected, reports.view holders read the page and others are refused', function () {
    $report = mrsReport(mrsRow());

    $this->get(route('monthly-reports.show', $report))->assertRedirect(route('login'));
    $this->actingAs(userWithRole('Team Member'))->get(route('monthly-reports.show', $report))->assertOk()->assertDontSee('wire:model.live.blur', false);
    $this->actingAs(User::factory()->create())->get(route('monthly-reports.show', $report))->assertForbidden();
});

test('the grid shows the code, both names, the frequency note, the target and the preparer\'s inputs; a blur saves that line only', function () {
    $report = mrsReport(mrsRow());
    $line = mrsLine($report, ['name_ar' => 'عدد الأطفال الملقحين', 'name_en' => 'Children vaccinated', 'frequency_note' => 'Counted at each session']);
    $other = mrsLine($report);

    mrsPage($report)
        ->assertSeeText($line->libraryIndicator->code)
        ->assertSeeText('Children vaccinated')
        ->assertSeeText('عدد الأطفال الملقحين')
        ->assertSeeText('Counted at each session')
        ->assertSeeHtml('data-target="'.$line->id.'"')
        ->assertSeeHtml('wire:model.live.blur="figures.'.$line->id.'.value"')
        ->set('figures.'.$line->id.'.value', '12')
        ->assertHasNoErrors();

    expect((float) $line->fresh()->value)->toBe(12.0)
        ->and($other->fresh()->value)->toBeNull()
        ->and($report->fresh()->prepared_by)->toBe($this->owner->id);
});

test('an invalid autosaved number leaves the saved value intact and explains the correction', function () {
    $report = mrsReport(mrsRow());
    $line = mrsLine($report);
    $field = 'figures.'.$line->id.'.value';

    mrsPage($report)->set($field, '12')->assertHasNoErrors()
        ->set($field, '-1')->assertHasErrors([$field => __('monthly_reports.nonnegative_value')])
        ->assertSee(__('monthly_reports.save_needs_attention'));

    expect((float) $line->fresh()->value)->toBe(12.0);
});

test('figures sent as one whole array save the line', function () {
    $report = mrsReport(mrsRow());
    $line = mrsLine($report);
    $page = mrsPage($report);
    $figures = $page->get('figures');
    $figures[$line->id]['value'] = '7';

    $page->set('figures', $figures)->assertHasNoErrors();

    expect((float) $line->fresh()->value)->toBe(7.0);
});

test('a whole-array update saves the preparer\'s lines and leaves a MEAL line and every typed value alone', function () {
    $report = mrsReport(mrsRow());
    $first = mrsLine($report);
    mrsLine($report, enteredBy: IndicatorCollector::Meal);
    $last = mrsLine($report);
    $page = mrsPage($report);
    $figures = $page->get('figures');
    $figures[$first->id]['value'] = '5';
    $figures[$last->id]['value'] = '7';

    $page->set('figures', $figures)
        ->assertHasNoErrors()
        ->assertNotDispatched('toast-show', mrsToast(__('monthly_reports.not_allowed')));

    expect((float) $first->fresh()->value)->toBe(5.0)
        ->and((float) $last->fresh()->value)->toBe(7.0)
        ->and($page->get('figures')[$last->id]['value'])->toBe('7');
});

test('a refused line puts back only that line and keeps what was typed in the others', function () {
    $report = mrsReport(mrsRow());
    $meal = mrsLine($report, enteredBy: IndicatorCollector::Meal);
    $line = mrsLine($report);
    $page = mrsPage($report)->set('figures.'.$line->id.'.value', '-1')->assertHasErrors('figures.'.$line->id.'.value');

    $page->set('figures.'.$meal->id.'.value', '9')
        ->assertDispatched('toast-show', mrsToast(__('monthly_reports.not_allowed')));

    expect($page->get('figures')[$line->id]['value'])->toBe('-1')
        ->and($page->get('figures')[$meal->id]['value'])->toBe('')
        ->and($meal->fresh()->value)->toBeNull();
});

test('an error on a disaggregated ratio shows under its breakdown', function (array $typed, string $field, string $message) {
    $report = mrsReport(mrsRow());
    $line = mrsLine($report, ['measure' => IndicatorMeasure::Percentage, 'denominator_basis' => DenominatorBasis::Entered, 'is_disaggregated' => true]);
    $page = mrsPage($report);
    $state = $page->get('figures')[$line->id];
    $state['breakdowns']['male'] = [...$state['breakdowns']['male'], ...$typed];

    $page->set('figures.'.$line->id, $state)
        ->assertHasErrors(['figures.'.$line->id.'.'.$field => __($message)])
        ->assertSeeHtml('data-entry-error>'.e(__($message)).'</p>');

    expect($line->fresh()->numerator)->toBeNull();
})->with([
    'numerator above denominator' => [['numerator' => '5', 'denominator' => '2'], 'numerator', 'monthly_reports.numerator_above_denominator'],
    'numerator without denominator' => [['numerator' => '4'], 'denominator', 'monthly_reports.value_required'],
]);

test('a split share\'s ratio error shows on that share', function () {
    $report = mrsReport(mrsRow(DonorAttribution::Split));
    $line = mrsLine($report, ['measure' => IndicatorMeasure::Percentage, 'denominator_basis' => DenominatorBasis::Entered], [null, null]);
    [$first, $second] = $line->shares->pluck('id')->all();
    $page = mrsPage($report);
    $state = $page->get('figures')[$line->id];
    $state['shares'][$first] = [...$state['shares'][$first], 'numerator' => '1', 'denominator' => '4'];
    $state['shares'][$second]['not_measured'] = true;

    $page->set('figures.'.$line->id, $state)->assertHasNoErrors();
    expect((float) $line->fresh()->value)->toBe(25.0);

    $page->set('figures.'.$line->id.'.shares.'.$first.'.numerator', '5')
        ->assertHasErrors(['figures.'.$line->id.'.shares.'.$first.'.numerator' => __('monthly_reports.numerator_above_denominator')])
        ->assertSee(__('monthly_reports.numerator_above_denominator'));
});

test('a figure too large for its column is refused on its input, never a server error', function () {
    $report = mrsReport(mrsRow());
    $ratio = mrsLine($report, ['measure' => IndicatorMeasure::Average]);
    $counts = mrsLine($report, ['is_disaggregated' => true]);
    $tiny = mrsLine($report, ['measure' => IndicatorMeasure::Average]);
    $largest = number_format(SaveMonthlyReportLines::MaxFigure, 2);
    $page = mrsPage($report);

    $page->set('figures.'.$ratio->id.'.numerator', '99999999999')
        ->assertHasErrors(['figures.'.$ratio->id.'.numerator' => __('monthly_reports.number_too_large', ['max' => $largest])])
        ->assertSee(__('monthly_reports.number_too_large', ['max' => $largest]));

    $page->set('figures.'.$counts->id.'.breakdowns.male.value', '9999999999')
        ->set('figures.'.$counts->id.'.breakdowns.female.value', '9999999999')
        ->assertHasErrors(['figures.'.$counts->id.'.value' => __('monthly_reports.total_too_large', ['max' => $largest])])
        ->assertSee(__('monthly_reports.total_too_large', ['max' => $largest]));

    $state = $page->get('figures')[$tiny->id];
    $page->set('figures.'.$tiny->id, [...$state, 'numerator' => '9999999999', 'denominator' => '0.01'])
        ->assertHasErrors('figures.'.$tiny->id.'.numerator');

    expect($ratio->fresh()->numerator)->toBeNull()
        ->and((float) $counts->fresh()->value)->toBe(9999999999.0, 'the male figure alone was saved; the sum was refused')
        ->and($tiny->fresh()->value)->toBeNull();
});

test('a split total too large for the line is refused on the line', function () {
    $report = mrsReport(mrsRow(DonorAttribution::Split));
    $line = mrsLine($report, ['measure' => IndicatorMeasure::Percentage, 'denominator_basis' => DenominatorBasis::Entered], [null, null]);
    [$first, $second] = $line->shares->pluck('id')->all();
    $page = mrsPage($report);
    $state = $page->get('figures')[$line->id];
    $state['shares'][$first] = [...$state['shares'][$first], 'numerator' => '9000000000', 'denominator' => '9000000000'];
    $state['shares'][$second] = [...$state['shares'][$second], 'numerator' => '9000000000', 'denominator' => '9000000000'];
    $message = __('monthly_reports.total_too_large', ['max' => number_format(SaveMonthlyReportLines::MaxFigure, 2)]);

    $page->set('figures.'.$line->id, $state)
        ->assertHasErrors(['figures.'.$line->id => $message])
        ->assertSee($message);

    expect($line->fresh()->numerator)->toBeNull();
});

test('a figure that is not a number gets a readable message', function () {
    $report = mrsReport(mrsRow());
    $line = mrsLine($report);

    mrsPage($report)
        ->set('figures.'.$line->id.'.value', 'abc')
        ->assertHasErrors(['figures.'.$line->id.'.value' => __('monthly_reports.enter_a_number')])
        ->assertSee(__('monthly_reports.enter_a_number'));
});

test('Arabic-Indic digits and the Arabic decimal separator are read as the number they are', function () {
    $report = mrsReport(mrsRow());
    $count = mrsLine($report);
    $ratio = mrsLine($report, ['measure' => IndicatorMeasure::Average]);
    $page = mrsPage($report)->set('figures.'.$count->id.'.value', '٣٢')->assertHasNoErrors();
    $state = $page->get('figures')[$ratio->id];

    $page->set('figures.'.$ratio->id, [...$state, 'numerator' => '۱٫۵', 'denominator' => '٣'])->assertHasNoErrors();

    expect((float) $count->fresh()->value)->toBe(32.0)
        ->and($page->get('figures')[$count->id]['value'])->toBe('32')
        ->and((float) $ratio->fresh()->numerator)->toBe(1.5)
        ->and((float) $ratio->fresh()->value)->toBe(0.5);
});

test('opening and closing the attach dialog keeps the error of a refused figure', function () {
    $report = mrsReport(mrsRow());
    $line = mrsLine($report);

    mrsPage($report)
        ->set('figures.'.$line->id.'.value', '-5')
        ->call('openReportFileModal')
        ->assertHasErrors('figures.'.$line->id.'.value')
        ->call('closeFileModal')
        ->assertHasErrors('figures.'.$line->id.'.value');
});

test('a line id from another report shows an error and writes nothing', function () {
    $report = mrsReport(mrsRow());
    mrsLine($report);
    $foreign = mrsLine(mrsReport(mrsRow(), '2026-11-01'));

    mrsPage($report)
        ->set('figures.'.$foreign->id.'.value', '5')
        ->assertHasErrors('figures.'.$foreign->id);

    expect($foreign->fresh()->value)->toBeNull();
});

test('a server error on a figure is shown inline on that input', function () {
    $report = mrsReport(mrsRow());
    $line = mrsLine($report, ['measure' => IndicatorMeasure::Percentage, 'denominator_basis' => DenominatorBasis::Fixed], [180], 180);

    mrsPage($report)
        ->set('figures.'.$line->id.'.numerator', '181')
        ->assertHasErrors(['figures.'.$line->id.'.numerator' => __('monthly_reports.above_fixed_denominator', ['count' => 180])]);

    expect($line->fresh()->numerator)->toBeNull();
});

test('a fixed percentage takes the count, shows the proposal denominator and the computed percentage read-only', function () {
    $report = mrsReport(mrsRow());
    $line = mrsLine($report, ['measure' => IndicatorMeasure::Percentage, 'denominator_basis' => DenominatorBasis::Fixed, 'numerator_label' => 'Trained teachers'], [180], 180);

    mrsPage($report)
        ->assertSeeText('Trained teachers')
        ->assertSeeText(__('monthly_reports.out_of_beneficiaries', ['count' => '180']))
        ->assertDontSeeHtml('wire:model.live.blur="figures.'.$line->id.'.denominator"')
        ->set('figures.'.$line->id.'.numerator', '36')
        ->assertSeeHtml('data-computed="'.$line->id.'">20%');
});

test('a ratio takes numerator and denominator, and Not measured saves no value', function () {
    $report = mrsReport(mrsRow());
    $line = mrsLine($report, ['measure' => IndicatorMeasure::Percentage, 'denominator_basis' => DenominatorBasis::Entered, 'numerator_label' => 'Passed', 'denominator_label' => 'Tested']);

    $page = mrsPage($report)
        ->assertSeeText('Passed')
        ->assertSeeText('Tested')
        ->assertSeeHtml('wire:model.live.blur="figures.'.$line->id.'.numerator"')
        ->assertSeeHtml('wire:model.live.blur="figures.'.$line->id.'.denominator"')
        ->set('figures.'.$line->id.'.numerator', '30')
        ->set('figures.'.$line->id.'.denominator', '40')
        ->assertSeeHtml('data-computed="'.$line->id.'">75%');

    expect((float) $line->fresh()->value)->toBe(75.0);

    $page->set('figures.'.$line->id.'.not_measured', true)->assertHasNoErrors();

    expect($line->fresh()->value)->toBeNull()
        ->and($line->fresh()->not_measured)->toBeTrue();
});

test('split attribution shows one sub-row per donor share and the line total', function () {
    $report = mrsReport(mrsRow(DonorAttribution::Split));
    $line = mrsLine($report, shareDenominators: [null, null], donorNames: ['UNICEF', 'ECHO']);
    [$first, $second] = $line->shares->all();

    mrsPage($report)
        ->assertSeeText('UNICEF')
        ->assertSeeText('ECHO')
        ->assertSeeHtml('data-share="'.$first->id.'"')
        ->assertSeeHtml('data-share="'.$second->id.'"')
        ->set('figures.'.$line->id.'.shares.'.$first->id.'.value', '6')
        ->set('figures.'.$line->id.'.shares.'.$second->id.'.value', '4')
        ->assertSeeHtml('data-split-total="'.$line->id.'">10');

    expect((float) $line->fresh()->value)->toBe(10.0);
});

test('a disaggregated line takes males and females with persons with disabilities, and the total is their sum', function () {
    $report = mrsReport(mrsRow());
    $line = mrsLine($report, ['is_disaggregated' => true]);

    mrsPage($report)
        ->assertSeeHtml('wire:model.live.blur="figures.'.$line->id.'.breakdowns.male.value"')
        ->assertSeeHtml('wire:model.live.blur="figures.'.$line->id.'.breakdowns.female.disabled_value"')
        ->assertDontSeeHtml('wire:model.live.blur="figures.'.$line->id.'.value"')
        ->set('figures.'.$line->id.'.breakdowns.male.value', '10')
        ->set('figures.'.$line->id.'.breakdowns.female.value', '17')
        ->set('figures.'.$line->id.'.breakdowns.female.disabled_value', '2')
        ->assertHasNoErrors();

    expect((float) $line->fresh()->value)->toBe(27.0)
        ->and((float) $line->fresh()->breakdowns()->where('gender', 'female')->value('disabled_value'))->toBe(2.0);
});

test('a MEAL line is read-only for the manager; the officer fills it while submitted and his approval waits for it', function () {
    $draft = mrsReport(mrsRow());
    $draftMeal = mrsLine($draft, enteredBy: IndicatorCollector::Meal);

    mrsPage($draft)
        ->assertSeeText(__('monthly_reports.filled_by_meal'))
        ->assertDontSeeHtml('wire:model.live.blur="figures.'.$draftMeal->id.'.value"');

    $submitted = mrsReport(mrsRow(), status: MonthlyReportStatus::Submitted);
    $manager = mrsLine($submitted);
    $meal = mrsLine($submitted, enteredBy: IndicatorCollector::Meal);

    mrsPage($submitted, $this->officer)
        ->assertDontSeeHtml('wire:model.live.blur="figures.'.$manager->id.'.value"')
        ->assertSeeHtml('wire:model.live.blur="figures.'.$meal->id.'.value"')
        ->assertSeeHtml('data-validate-blocked')
        ->assertSeeText(__('monthly_reports.meal_lines_pending'))
        ->set('figures.'.$meal->id.'.value', '8')
        ->assertDontSeeHtml('data-validate-blocked')
        ->call('openOfficerApproveModal')
        ->assertSet('showOfficerApproveModal', true)
        ->call('approveAsOfficer')
        ->assertSet('showOfficerApproveModal', false);

    expect((float) $meal->fresh()->value)->toBe(8.0)
        ->and($submitted->fresh()->status)->toBe(MonthlyReportStatus::Submitted)
        ->and($submitted->fresh()->officer_approved_at)->not->toBeNull();
});

test('Submit lists the incomplete lines, then locks the report: no inputs and a save shows the locked message', function () {
    $report = mrsReport(mrsRow());
    $line = mrsLine($report, ['name_en' => 'Sessions held']);
    fillBeneficiaries($report);

    $page = mrsPage($report)
        ->call('openSubmitModal')
        ->assertSet('showSubmitModal', true)
        ->assertSeeHtml('data-incomplete-line="'.$line->id.'"')
        ->set('figures.'.$line->id.'.value', '0')
        ->assertDontSeeHtml('data-incomplete-line="'.$line->id.'"')
        ->call('submitReport')
        ->assertSet('showSubmitModal', false)
        ->assertDontSeeHtml('wire:model.live.blur="figures.'.$line->id.'.value"')
        ->set('figures.'.$line->id.'.value', '9')
        ->assertDispatched('toast-show', mrsToast(__('monthly_reports.locked')));

    expect($report->fresh()->status)->toBe(MonthlyReportStatus::Submitted)
        ->and((float) $line->fresh()->value)->toBe(0.0);
});

test('Submit is disabled with the reason before the last working day of the month', function () {
    $this->travelTo('2026-10-15 10:00:00');
    $report = mrsReport(mrsRow());
    mrsLine($report);

    $html = mrsPage($report)
        ->assertSeeText(__('monthly_reports.submit_too_early'))
        ->html();

    preg_match('/<p[^>]*data-submit-blocked[^>]*>/', $html, $tag);
    expect($tag[0] ?? '')->not->toContain('text-status-critical');
});

test('with no MEAL officer Send is blocked with a red message', function () {
    MealCoverageAssignment::query()->delete();
    $report = fillBeneficiaries(mrsReport(mrsRow()));
    $page = mrsPage($report)->assertSeeText(__('monthly_reports.approval.no_officer'));

    preg_match('/<p[^>]*data-submit-blocked[^>]*>/', $page->html(), $tag);
    expect($tag[0] ?? '')->toContain('text-status-critical');

    $page->call('submitReport')->assertHasErrors('workflow');
    expect($report->fresh()->status)->toBe(MonthlyReportStatus::Draft);
});

test('Submit is disabled with the reason while the earlier month is unsubmitted', function () {
    $this->travelTo('2026-12-01 10:00:00');
    $row = mrsRow();
    mrsLine(mrsReport($row, '2026-10-01'));
    $november = mrsReport($row, '2026-11-01');
    mrsLine($november);

    mrsPage($november)
        ->assertSeeHtml('data-submit-blocked')
        ->assertSeeText(__('monthly_reports.submit_previous_first', ['month' => 'October 2026']));
});

test('the officer sees Approve and Return without manager inputs; Return needs a reason of 10 characters', function () {
    $report = mrsReport(mrsRow(), status: MonthlyReportStatus::Submitted);
    $line = mrsLine($report);

    mrsPage($report, $this->officer)
        ->assertSeeHtml('data-test="officer-approve-button"')
        ->assertSeeHtml('data-test="return-button"')
        ->assertDontSeeHtml('wire:model.live.blur="figures.'.$line->id.'.value"')
        ->call('openReturnModal')
        ->assertSet('showReturnModal', true)
        ->set('returnReason', 'Too short')
        ->call('returnReport')
        ->assertHasErrors(['returnReason' => __('monthly_reports.reason_min')])
        ->set('returnReason', 'Attendance sheets are missing for week 2.')
        ->call('returnReport')
        ->assertHasNoErrors()
        ->assertSet('showReturnModal', false)
        ->assertSeeText('Attendance sheets are missing for week 2.');

    expect($report->fresh()->status)->toBe(MonthlyReportStatus::Draft)
        ->and($report->fresh()->return_reason)->toBe('Attendance sheets are missing for week 2.');
});

test('the manager requests a reopen of a validated month and the MEAL Manager grants it', function () {
    $report = mrsReport(mrsRow(), status: MonthlyReportStatus::Validated);
    mrsLine($report);

    mrsPage($report)
        ->assertSeeHtml('data-test="reopen-button"')
        ->call('openReopenModal')
        ->assertSet('showReopenModal', true)
        ->set('reopenReason', 'Two sessions were counted twice in week 3.')
        ->call('requestReopen')
        ->assertHasNoErrors()
        ->assertSet('showReopenModal', false)
        ->assertSeeHtml('data-reopen-request')
        ->assertDontSeeHtml('data-test="reopen-button"');

    $request = MonthlyReportReopenRequest::query()->sole();

    mrsPage($report, mealManager())
        ->call('openDecisionModal', $request->id)
        ->assertSet('showDecisionModal', true)
        ->call('decideReopen', true)
        ->assertHasNoErrors()
        ->assertSet('showDecisionModal', false);

    expect($request->fresh()->status)->toBe(ReopenRequestStatus::Granted)
        ->and($report->fresh()->status)->toBe(MonthlyReportStatus::Draft);
});

test('a decision on another report\'s request is refused', function () {
    $report = mrsReport(mrsRow(), status: MonthlyReportStatus::Validated);
    $foreign = Activity::withoutRecording(fn () => MonthlyReportReopenRequest::factory()->create(['requested_by' => $this->owner->id]));

    mrsPage($report, mealManager())
        ->call('openDecisionModal', $foreign->id)
        ->assertNotFound();
});

test('MEAL marks a submitted report as seen and the page shows when', function () {
    $report = mrsReport(mrsRow(), status: MonthlyReportStatus::Submitted);

    mrsPage($report, $this->officer)
        ->call('markSeen')
        ->assertDontSeeHtml('data-test="mark-seen-button"')
        ->assertSeeHtml('data-seen');

    expect($report->fresh()->seen_by_meal_at)->not->toBeNull();
});

/*
| Page review, 5 Nov 2026: a validator reading a locked report was told it was
| "Saved" and that it "can still be submitted", and the header named the
| project three times.
*/

test('a validator reading a submitted report with no lines sees no save state and no submit advice', function () {
    $report = mrsReport(mrsRow(), status: MonthlyReportStatus::Submitted);

    mrsPage($report, $this->officer)
        ->assertSeeHtml('data-test="officer-approve-button"')
        ->assertSeeText(__('monthly_reports.nothing_this_month'))
        ->assertDontSeeText(__('monthly_reports.nothing_this_month_submit'))
        ->assertDontSeeHtml('data-save-state');
});

test('the preparer of a draft with no lines is still told it can be submitted, and sees the save state', function () {
    $this->travelTo('2026-11-20 10:00:00');
    $report = mrsReport(mrsRow(), '2026-11-01');

    mrsPage($report)
        ->assertSeeText(__('monthly_reports.nothing_this_month_submit'))
        ->assertDontSeeText(__('monthly_reports.no_lines_body'))
        ->assertSeeHtml('data-save-state');
});

test('the header names the place and the proposals, not a page of the place, and says "Not seen yet" only while the report waits for MEAL', function () {
    $row = mrsRow();
    $validated = mrsReport($row, '2026-09-01', MonthlyReportStatus::Validated);
    $submitted = mrsReport($row, '2026-10-01', MonthlyReportStatus::Submitted);
    $place = app(MonthlyReportNames::class)->place($validated->template);

    mrsPage($validated, $this->officer)
        ->assertSeeText($place)
        ->assertSeeHtml('data-covers-proposals')
        ->assertSeeText('Hope Center Aleppo')
        ->assertDontSeeHtml('href="'.route('projects.show', $row).'"')
        ->assertDontSeeText(__('monthly_reports.not_seen_yet'));
    mrsPage($submitted, $this->officer)->assertSeeText(__('monthly_reports.not_seen_yet'));
});

test('the header place says the center, field work or that the center is not set', function () {
    $row = mrsRow();
    $report = mrsReport($row);
    $template = $report->template;
    $center = insertHrCenter($this->city, 'Zone Center Aleppo');

    mrsPage($report)
        ->assertSeeText(__('monthly_reports.place_center_not_set'))
        ->assertSeeHtml('<dd dir="auto" class="mrp-head-unset">'.__('monthly_reports.head_not_set').'</dd>');

    Activity::withoutRecording(fn () => $template->forceFill(['center_id' => $center, 'city_wide' => false])->save());
    mrsPage($report)->assertSeeText('Zone Center Aleppo')->assertDontSeeText(__('monthly_reports.place_center_not_set'));

    Activity::withoutRecording(fn () => $template->forceFill(['center_id' => null, 'city_wide' => true])->save());
    mrsPage($report)->assertSeeText(__('monthly_reports.place_field_work'));
});

test('a month with nothing in it reads as one line, not three empty boxes', function () {
    $report = mrsReport(mrsRow(), status: MonthlyReportStatus::Submitted);

    mrsPage($report, $this->officer)
        ->assertSeeHtml('data-empty-month')
        ->assertSeeText(__('monthly_reports.nothing_this_month'))
        ->assertDontSeeText(__('monthly_reports.no_activities'))
        ->assertDontSeeText(__('monthly_reports.no_questions'))
        ->assertDontSeeHtml('min-h-64');
});

test('an empty section next to filled ones is a single line', function () {
    $report = mrsReport(mrsRow(), status: MonthlyReportStatus::Submitted);
    mrsLine($report);

    mrsPage($report, $this->officer)
        ->assertDontSeeHtml('data-empty-month')
        ->assertSeeHtml('data-empty-line="activities"')
        ->assertSeeHtml('data-empty-line="answers"')
        ->assertDontSeeHtml('min-h-64');
});

test('Refresh Lines adds the line of a target confirmed after the month opened', function () {
    $row = mrsRow();
    $report = mrsReport($row);
    // Already built: opening the page builds only a draft with no line at all.
    mrsLine($report);
    $page = mrsPage($report)->assertDontSeeText('Late indicator');
    mrsConfirmedTemplateLine($row, $report, 'Late indicator');

    $page->call('refreshLines')
        ->assertDispatched('toast-show', mrsToast(trans_choice('monthly_reports.lines_added', 1, ['count' => 1])))
        ->assertSeeText('Late indicator');

    expect($report->lines()->count())->toBe(2);
});

test('a started draft the daily prepare never reached gets its lines when its preparer opens it, not when a validator or a viewer does', function () {
    $row = mrsRow();
    $report = mrsReport($row);
    mrsConfirmedTemplateLine($row, $report, 'Backlog indicator');

    mrsPage($report, $this->officer)->assertDontSeeText('Backlog indicator');
    mrsPage($report, userWithRole('Team Member'))->assertDontSeeText('Backlog indicator');

    expect($report->lines()->count())->toBe(0);

    mrsPage($report)
        ->assertSeeText('Backlog indicator')
        ->assertDontSeeHtml('data-empty-month');

    expect($report->lines()->count())->toBe(1);
});

test('the header warns when the owner works at another center, without blocking', function () {
    $row = mrsRow();
    $ownCenter = insertHrCenter($this->city);
    $otherCenter = insertHrCenter($this->city, 'Other');
    insertHrContract($this->ownerEmployee, insertHrPosition(insertHrDepartment(), centerId: $ownCenter));
    Activity::withoutRecording(fn () => $row->centers()->create(['center_id' => $otherCenter]));
    $report = mrsReport($row);
    $line = mrsLine($report);

    mrsPage($report)
        ->assertSeeText(__('monthly_reports.owner_center_mismatch'))
        ->assertSeeHtml('wire:model.live.blur="figures.'.$line->id.'.value"');
});

test('the preparer deletes a never-submitted draft and lands on the Report Tracker', function () {
    $report = mrsReport(mrsRow());

    mrsPage($report)
        ->call('openDeleteModal')
        ->assertSet('showDeleteModal', true)
        ->call('deleteReport')
        ->assertRedirect(route('active-reports.index', ['kind' => 'monthly']));

    expect(MonthlyReport::query()->whereKey($report->id)->exists())->toBeFalse();
});

test('a stale page turns a blur into a toast and reloads the report', function () {
    $report = mrsReport(mrsRow());
    $line = mrsLine($report);
    $page = mrsPage($report);

    Activity::withoutRecording(fn () => $report->forceFill(['status' => MonthlyReportStatus::Submitted, 'submitted_at' => now(), 'submitted_by' => $this->owner->id])->save());

    $page->set('figures.'.$line->id.'.value', '4')
        ->assertDispatched('toast-show', mrsToast(__('monthly_reports.stale')))
        ->assertDontSeeHtml('wire:model.live.blur="figures.'.$line->id.'.value"');

    expect($line->fresh()->value)->toBeNull();
});

test('the page reads a fixed number of queries for 5 and for 40 lines', function () {
    $row = mrsRow(DonorAttribution::Split);
    $small = mrsReport($row, '2026-10-01');
    $large = mrsReport($row, '2026-11-01');

    foreach (range(1, 5) as $index) {
        mrsLine($small, ['is_disaggregated' => $index === 1], [null, null]);
    }

    foreach (range(1, 40) as $index) {
        mrsLine($large, ['is_disaggregated' => $index === 1], [null, null]);
    }

    $count = function (MonthlyReport $report): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        mrsPage($report);

        return $queries;
    };

    mrsPage($small);

    expect($count($large))->toBe($count($small));
});

test('the page renders in Arabic right to left', function () {
    $report = mrsReport(mrsRow());
    mrsLine($report);
    $this->owner->forceFill(['locale' => 'ar'])->save();

    $this->actingAs($this->owner)->get(route('monthly-reports.show', $report))
        ->assertOk()
        ->assertSee('dir="rtl"', false)
        ->assertSee(trans('monthly_reports.grid_indicator', [], 'ar'));
});

/*
| Slice 2: activities this month, answers and typed evidence (contracts §13,
| §13.1 items 3 and 4, §16; D-42, D-43a, D-49b, D-51).
*/

/**
 * An activity of the row's proposal, which carries the row's template.
 */
function mrsActivity(ProposalLocation $row, ActivityKind $kind = ActivityKind::Continuous, string $statement = 'Run parenting sessions'): Result
{
    // The report lists the activities of its template's proposals (Y-03).
    mrsTemplate($row);

    return Activity::withoutRecording(function () use ($row, $kind, $statement): Result {
        $proposal = $row->proposal;

        $output = Result::factory()->type(ResultType::Output)->create(['proposal_id' => $proposal->id]);

        return Result::factory()->activity($output)->create(['activity_kind' => $kind, 'statement' => $statement]);
    });
}

/**
 * A fake private disk. The suite travels to November while the temporary
 * upload is written with today's real time, so Livewire's "older than 24
 * hours" cleanup would delete it before saveFile reads it.
 */
function mrsFakeStorage(): void
{
    Storage::fake('local');
    config(['livewire.temporary_file_upload.cleanup' => false]);
}

/**
 * @param  list<int>|null  $weeks
 */
function mrsSchedule(Result $activity, string $month, ?array $weeks = null): void
{
    ActivitySchedule::query()->create(['result_id' => $activity->id, 'month' => $month, 'weeks' => $weeks]);
}

test('an activity\'s status select offers only the statuses of its kind', function () {
    $row = mrsRow();
    $report = mrsReport($row);
    $continuous = mrsActivity($row);
    $event = mrsActivity($row, ActivityKind::Event, 'Open day');
    mrsSchedule($continuous, '2026-10-01');
    mrsSchedule($event, '2026-10-01');

    mrsPage($report)
        ->assertSeeText('Run parenting sessions')
        ->assertSeeHtml('data-activity-option="'.$continuous->id.'-ongoing"')
        ->assertDontSeeHtml('data-activity-option="'.$continuous->id.'-conducted"')
        ->assertSeeHtml('data-activity-option="'.$event->id.'-conducted"')
        ->assertDontSeeHtml('data-activity-option="'.$event->id.'-ongoing"');
});

test('each status asks for its own inputs and saves the activity row', function () {
    $row = mrsRow();
    $report = mrsReport($row);
    $activity = mrsActivity($row);
    mrsSchedule($activity, '2026-10-01');
    $key = 'activityEntries.'.$activity->id;

    $page = mrsPage($report)
        ->set($key.'.status', 'started')
        ->assertHasErrors([$key.'.started_on' => __('monthly_reports.activity_date_required')])
        ->assertSeeHtml('wire:model.live.blur="'.$key.'.started_on"')
        ->assertDontSeeHtml('wire:model.live.blur="'.$key.'.reason"')
        ->set($key.'.started_on', '2026-10-12')
        ->assertHasNoErrors();

    $entry = MonthlyReportActivityEntry::query()->where('monthly_report_id', $report->id)->sole();
    expect($entry->status)->toBe(ActivityStatus::Started)
        ->and(CarbonImmutable::parse($entry->started_on)->toDateString())->toBe('2026-10-12');

    $page->set($key.'.status', 'not_started')
        ->assertSeeHtml('wire:model.live.blur="'.$key.'.reason"')
        ->set($key.'.reason', 'Too short')
        ->assertHasErrors([$key.'.reason' => __('monthly_reports.activity_reason_min')]);

    expect($entry->fresh()->status)->toBe(ActivityStatus::Started);
});

test('activity rows sent as one whole array save the row', function () {
    $row = mrsRow();
    $report = mrsReport($row);
    $activity = mrsActivity($row);
    mrsSchedule($activity, '2026-10-01');
    $page = mrsPage($report);
    $entries = $page->get('activityEntries');
    $entries[$activity->id]['status'] = 'ongoing';

    $page->set('activityEntries', $entries)->assertHasNoErrors();

    expect(MonthlyReportActivityEntry::query()->where('monthly_report_id', $report->id)->sole()->status)->toBe(ActivityStatus::Ongoing);
});

test('a whole-array update leaves an untouched activity without an entry', function () {
    $row = mrsRow();
    $report = mrsReport($row);
    $touched = mrsActivity($row);
    $untouched = mrsActivity($row, statement: 'Train volunteers');
    mrsSchedule($touched, '2026-10-01');
    mrsSchedule($untouched, '2026-10-01');
    $page = mrsPage($report);
    $entries = $page->get('activityEntries');
    $entries[$touched->id]['status'] = 'ongoing';

    $page->set('activityEntries', $entries)->assertHasNoErrors();

    expect(MonthlyReportActivityEntry::query()->where('monthly_report_id', $report->id)->pluck('result_id')->all())->toBe([$touched->id]);
});

test('a refused beneficiaries save keeps what was typed in the activities', function () {
    $row = mrsRow();
    $report = mrsReport($row);
    $activity = mrsActivity($row);
    mrsSchedule($activity, '2026-10-01');
    $page = mrsPage($report)
        ->set('activityEntries.'.$activity->id.'.status', 'not_started')
        ->set('activityEntries.'.$activity->id.'.reason', 'Too short')
        ->assertHasErrors('activityEntries.'.$activity->id.'.reason');
    $this->owner->syncRoles([]);

    $page->set('beneficiaries.completed.0.male', '1')
        ->set('beneficiaries.completed.0.female', '1')
        ->assertDispatched('toast-show', mrsToast(__('monthly_reports.not_allowed')));

    expect($page->get('activityEntries')[$activity->id]['reason'])->toBe('Too short');
});

test('planned weeks and the carry-over badges are shown', function () {
    $this->travelTo('2026-12-02 10:00:00');
    $row = mrsRow();
    $november = mrsReport($row, '2026-11-01', MonthlyReportStatus::Validated);
    $report = mrsReport($row, '2026-12-01');
    $scheduled = mrsActivity($row, statement: 'Scheduled activity');
    mrsSchedule($scheduled, '2026-12-01', [2, 3]);
    $continuing = mrsActivity($row, statement: 'Continuing activity');
    $late = mrsActivity($row, statement: 'Late activity');
    // Statuses sit on the activity's proposal's row at the template's place (Y-15).
    ProjectActivityStatus::query()->create(['proposal_location_id' => $row->id, 'result_id' => $continuing->id, 'status' => ActivityStatus::Ongoing, 'monthly_report_id' => $november->id]);
    ProjectActivityStatus::query()->create(['proposal_location_id' => $row->id, 'result_id' => $late->id, 'status' => ActivityStatus::NotStarted, 'monthly_report_id' => $november->id]);

    mrsPage($report)
        ->assertSeeText(trans_choice('monthly_reports.planned_weeks', 2, ['weeks' => '2'.__('monthly_reports.weeks_and').'3']))
        ->assertSeeText(__('monthly_reports.continuing_from', ['month' => 'November 2026']))
        ->assertSeeText(__('monthly_reports.late_from', ['month' => 'November 2026']));
});

test('answers save with the question text, and quarter-end questions are labelled', function () {
    $this->travelTo('2026-12-02 10:00:00');
    $row = mrsRow();
    $template = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->confirmed()->forPlace($row->place(), $row->proposal)->create());
    $monthly = ReportTemplateQuestion::factory()->create(['report_template_id' => $template->id, 'text_ar' => 'ما أبرز الإنجازات؟', 'text_en' => 'What went well?']);
    ReportTemplateQuestion::factory()->create(['report_template_id' => $template->id, 'text_en' => 'Quarter lessons?', 'frequency' => NarrativeQuestionFrequency::QuarterEnd]);
    $report = mrsReport($row, '2026-12-01');

    mrsPage($report)
        ->assertSeeText('What went well?')
        ->assertSeeText('Quarter lessons?')
        ->assertSeeText(__('monthly_reports.quarter_end_question'))
        ->set('answers.'.$monthly->id, 'Three new groups started.')
        ->assertHasNoErrors();

    $answer = MonthlyReportAnswer::query()->sole();
    expect($answer->answer)->toBe('Three new groups started.')
        ->and($answer->question_text)->toBe('ما أبرز الإنجازات؟');
});

test('answers sent as one whole array save the answer', function () {
    $row = mrsRow();
    $template = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->confirmed()->forPlace($row->place(), $row->proposal)->create());
    $question = ReportTemplateQuestion::factory()->create(['report_template_id' => $template->id]);
    $report = mrsReport($row);

    mrsPage($report)
        ->set('answers', [$question->id => 'Two groups started.'])
        ->assertHasNoErrors();

    expect(MonthlyReportAnswer::query()->sole()->answer)->toBe('Two groups started.');
});

test('evidence uploads to a line, downloads through its report only and deletes', function () {
    mrsFakeStorage();
    $row = mrsRow();
    $report = mrsReport($row);
    $line = mrsLine($report);
    $type = EvidenceType::factory()->create(['name_en' => 'Attendance sheet']);

    $page = mrsPage($report)
        ->call('openFileModal', $line->id, null)
        ->set('newFileTypeId', (string) $type->id)
        ->set('newFile', validUpload('evidence.pdf'))
        ->call('saveFile')
        ->assertHasNoErrors();

    $file = MonthlyReportFile::query()->sole();
    expect($file->monthly_report_line_id)->toBe($line->id)
        ->and($file->evidence_type_id)->toBe($type->id);
    $page->assertSeeHtml(route('monthly-reports.files.download', [$report, $file]));

    $this->app['auth']->forgetGuards();
    $this->get(route('monthly-reports.files.download', [$report, $file]))->assertRedirect(route('login'));
    $this->actingAs($this->owner)->get(route('monthly-reports.files.download', [$report, $file]))->assertOk();
    $other = mrsReport(mrsRow(), '2026-11-01');
    $this->actingAs($this->owner)->get(route('monthly-reports.files.download', [$other, $file]))->assertNotFound();

    $page->call('confirmDeleteFile', $file->id)
        ->call('deleteFile')
        ->assertHasNoErrors();

    expect(MonthlyReportFile::query()->count())->toBe(0);
});

test('evidence attaches to a saved activity entry', function () {
    mrsFakeStorage();
    $row = mrsRow();
    $report = mrsReport($row);
    $activity = mrsActivity($row);
    mrsSchedule($activity, '2026-10-01');
    $type = EvidenceType::factory()->create();

    $page = mrsPage($report)
        ->set('activityEntries.'.$activity->id.'.status', 'ongoing')
        ->assertHasNoErrors();
    $entry = MonthlyReportActivityEntry::query()->sole();

    $page->call('openFileModal', null, $entry->id)
        ->set('newFileTypeId', (string) $type->id)
        ->set('newFile', validUpload('photo.png'))
        ->call('saveFile')
        ->assertHasNoErrors();

    expect(MonthlyReportFile::query()->sole()->monthly_report_activity_entry_id)->toBe($entry->id);
});

test('a file of another report cannot be deleted from this page', function () {
    mrsFakeStorage();
    $report = mrsReport(mrsRow());
    $foreign = Activity::withoutRecording(fn (): MonthlyReportFile => MonthlyReportFile::factory()->create(['monthly_report_id' => mrsReport(mrsRow(), '2026-11-01')->id]));

    mrsPage($report)->call('confirmDeleteFile', $foreign->id)->assertNotFound();

    expect($foreign->fresh())->not->toBeNull();
});

test('the progress line counts what the preparer filled and lists what is still needed', function () {
    $row = mrsRow();
    $report = mrsReport($row);
    $filled = mrsLine($report);
    $empty = mrsLine($report);
    mrsLine($report, enteredBy: IndicatorCollector::Meal);
    $activity = mrsActivity($row);
    mrsSchedule($activity, '2026-10-01');
    Activity::withoutRecording(fn () => MonthlyReportFile::factory()->create(['monthly_report_id' => $report->id, 'uploaded_by' => $this->owner->id]));

    // Counted: the 2 manager lines, the 2 beneficiaries rows and the supporting file (attached). The activity status is optional.
    mrsPage($report)
        ->set('figures.'.$filled->id.'.value', '4')
        ->assertSeeText(__('monthly_reports.progress_done', ['done' => 2, 'total' => 5]))
        ->assertSeeHtml('data-still-needed')
        ->assertSeeText(trans_choice('monthly_reports.meal_lines_group', 1, ['count' => 1]))
        ->set('figures.'.$empty->id.'.value', '0')
        ->set('activityEntries.'.$activity->id.'.status', 'ongoing')
        ->assertSeeText(__('monthly_reports.progress_done', ['done' => 3, 'total' => 5]))
        ->set('beneficiaries.completed.0.male', '1')
        ->set('beneficiaries.completed.0.female', '1')
        ->set('beneficiaries.reached.0.male', '2')
        ->set('beneficiaries.reached.0.female', '2')
        ->assertSeeText(__('monthly_reports.progress_done', ['done' => 5, 'total' => 5]))
        ->assertSeeText(__('monthly_reports.all_done'))
        ->assertDontSeeHtml('data-still-needed');
});

/*
| Progress counts exactly what SubmitMonthlyReport checks: "Everything is
| filled" and a full bar mean Submit goes through, and anything Submit
| refuses without is listed as still needed.
*/

test('progress lists a completed activity without evidence and Submit refuses it until a file is attached', function () {
    mrsFakeStorage();
    $row = mrsRow();
    $report = fillBeneficiaries(mrsReport($row));
    $activity = mrsActivity($row);
    mrsSchedule($activity, '2026-10-01');
    $entry = Activity::withoutRecording(fn () => MonthlyReportActivityEntry::factory()->create([
        'monthly_report_id' => $report->id, 'result_id' => $activity->id, 'status' => ActivityStatus::Completed, 'completed_on' => '2026-10-20',
    ]));
    $page = mrsPage($report);

    expect($page->instance()->progress['needed'])->toBe([trans_choice('monthly_reports.needed_activity_evidence', 1, ['count' => 1])]);
    $page->assertSeeHtml('data-activity-needs-evidence="'.$activity->id.'"')
        ->call('submitReport')->assertHasErrors('workflow');

    $page->call('openFileModal', null, $entry->id)
        ->set('newFileTypeId', (string) Activity::withoutRecording(fn () => EvidenceType::factory()->create())->id)
        ->set('newFile', validUpload('photo.png'))
        ->call('saveFile')
        ->assertHasNoErrors()
        ->assertDontSeeHtml('data-activity-needs-evidence');

    $progress = $page->instance()->progress;
    expect($progress['needed'])->toBe([])
        ->and($progress['done'])->toBe($progress['total']);
    $page->call('submitReport')->assertHasNoErrors();
    expect($report->fresh()->status)->toBe(MonthlyReportStatus::Submitted);
});

test('an activity with no status is not needed: progress is full and Submit goes through', function () {
    $row = mrsRow();
    $report = fillBeneficiaries(mrsReport($row));
    $activity = mrsActivity($row);
    mrsSchedule($activity, '2026-10-01');
    $page = mrsPage($report);
    $progress = $page->instance()->progress;

    expect($progress['needed'])->toBe([])
        ->and($progress['done'])->toBe($progress['total']);
    $page->call('submitReport')->assertHasNoErrors();
    expect($report->fresh()->status)->toBe(MonthlyReportStatus::Submitted);
});

test('an unanswered question is optional: it is not counted in the bar', function () {
    $row = mrsRow();
    $report = fillBeneficiaries(mrsReport($row));
    Activity::withoutRecording(fn () => ReportTemplateQuestion::factory()->create(['report_template_id' => $report->report_template_id]));
    $page = mrsPage($report);
    $progress = $page->instance()->progress;

    expect($progress['needed'])->toBe([])
        ->and($progress['done'])->toBe($progress['total'])
        ->and($progress['percent'])->toBe(100);
    $page->call('submitReport')->assertHasNoErrors();
});

test('a required extra field is needed in progress and by Submit until it holds a valid value', function () {
    $row = mrsRow();
    $report = fillBeneficiaries(mrsReport($row));
    $field = Activity::withoutRecording(fn () => ReportTemplateField::factory()->create(['report_template_id' => $report->report_template_id, 'is_required' => true, 'type' => ExtraFieldType::Number]));
    $page = mrsPage($report);

    expect($page->instance()->progress['needed'])->toBe([trans_choice('monthly_reports.needed_fields', 1, ['count' => 1])]);
    $page->call('submitReport')->assertHasErrors('workflow');

    $page->set('fieldValues.'.$field->id, 'abc')
        ->assertHasErrors('fieldValues.'.$field->id)
        ->assertSee(__('extra_fields.value_number'))
        ->set('fieldValues.'.$field->id, '١٢')
        ->assertHasNoErrors()
        ->assertSet('fieldValues.'.$field->id, '12');

    expect($page->instance()->progress['needed'])->toBe([]);
    $page->call('submitReport')->assertHasNoErrors();
    expect($report->fresh()->status)->toBe(MonthlyReportStatus::Submitted);
});

test('a required supporting file kind is needed in progress and by Submit until attached, and the dialog shows its own errors', function () {
    mrsFakeStorage();
    $report = fillBeneficiaries(mrsReport(mrsRow()), withFile: false);
    $kind = Activity::withoutRecording(fn () => EvidenceType::factory()->create());
    $report->template->requiredFileTypes()->attach($kind->id, ['is_required' => true]);
    $page = mrsPage($report);

    expect($page->instance()->progress['needed'])->toBe([trans_choice('monthly_reports.needed_files', 1, ['count' => 1])]);
    $page->call('submitReport')->assertHasErrors('workflow');

    $page->call('openReportFileModal', $kind->id)
        ->set('newFileTypeId', '')
        ->call('saveFile')
        ->assertHasErrors(['newFileTypeId', 'newFile'])
        ->assertSee(__('monthly_reports.evidence_type_required'))
        ->assertSee(__('monthly_reports.file_required'));

    $page->set('newFileTypeId', (string) $kind->id)
        ->set('newFile', validUpload('proof.pdf'))
        ->call('saveFile')
        ->assertHasNoErrors();

    $progress = $page->instance()->progress;
    expect($progress['needed'])->toBe([])
        ->and($progress['done'])->toBe($progress['total']);
    $page->call('submitReport')->assertHasNoErrors();
    expect($report->fresh()->status)->toBe(MonthlyReportStatus::Submitted);
});

/*
| D-90 (Y-03 slice 3): a target shared by the centers of its row shows the
| target, how many centers share it and, read only, what they reached
| together from validated figures. A ratio pools the centers' counts (Dev 1,
| 18 Nov 2026): 45/50 and 5/10 reach 50/60, not 70% nor 50%.
*/

/**
 * A shared percentage target on a line of the report, carried by a row with
 * two centers; the other center's report has its own template.
 *
 * @return array{line: MonthlyReportLine, target: PlanIndicator, other: MonthlyReport}
 */
function mrsSharedRatioLine(MonthlyReport $report): array
{
    return Activity::withoutRecording(function () use ($report): array {
        $libraryIndicator = LibraryIndicator::factory()->create(['measure' => IndicatorMeasure::Percentage, 'denominator_basis' => DenominatorBasis::Entered]);
        $indicator = Indicator::factory()->create(['library_indicator_id' => $libraryIndicator->id, 'measure' => IndicatorMeasure::Percentage]);
        $proposal = Proposal::factory()->create();
        $programId = $report->template->program_id;
        $row = ProposalLocation::factory()->create(['proposal_id' => $proposal->id, 'city_id' => test()->city, 'program_id' => $programId]);
        $first = insertHrCenter(test()->city, 'Zone One');
        $second = insertHrCenter(test()->city, 'Zone Two');
        $row->centers()->create(['center_id' => $first]);
        $row->centers()->create(['center_id' => $second]);
        $target = PlanIndicator::factory()->forProposal($proposal)->create([
            'indicator_id' => $indicator->id, 'city_id' => test()->city, 'program_id' => $programId, 'all_centers' => true, 'target' => 90,
        ]);
        $line = MonthlyReportLine::factory()->create(['monthly_report_id' => $report->id, 'library_indicator_id' => $libraryIndicator->id]);
        MonthlyReportLineShare::factory()->create(['monthly_report_line_id' => $line->id, 'plan_indicator_id' => $target->id]);

        $otherTemplate = ReportTemplate::factory()->confirmed()->forPlace(new ReportPlace(test()->city, $programId, $second, false), $proposal)->create();
        $other = MonthlyReport::factory()->validated()->create(['report_template_id' => $otherTemplate->id, 'period' => '2026-09-01']);

        return ['line' => $line->load('shares'), 'target' => $target, 'other' => $other];
    });
}

function mrsMirror(PlanIndicator $target, MonthlyReport $report, float $numerator, float $denominator): void
{
    Activity::withoutRecording(fn () => Report::factory()->approved()->create([
        'plan_indicator_id' => $target->id,
        'monthly_report_id' => $report->id,
        'planned_date' => $report->period->endOfMonth()->toDateString(),
        'numerator' => $numerator,
        'denominator' => $denominator,
        'value' => round($numerator / $denominator * 100, 2),
    ]));
}

test('a shared target shows its centers and what they reached together, read only, before anything is validated', function () {
    $report = mrsReport(mrsRow());
    $shared = mrsSharedRatioLine($report);

    mrsPage($report)
        ->assertSeeHtml('data-shared-target="'.$shared['line']->id.'"')
        ->assertSeeText(trans_choice('monthly_reports.shared_with_centers', 2, ['count' => 2]))
        ->assertSeeText(__('monthly_reports.reached_together_none'));
});

test('a shared ratio target pools the centers\' validated counts', function () {
    $row = mrsRow();
    $validatedHere = mrsReport($row, '2026-09-01', MonthlyReportStatus::Validated);
    $report = mrsReport($row, '2026-10-01');
    $shared = mrsSharedRatioLine($report);
    mrsMirror($shared['target'], $validatedHere, 45, 50);
    mrsMirror($shared['target'], $shared['other'], 5, 10);

    mrsPage($report)
        ->assertSeeText('90%')
        ->assertSeeText(__('monthly_reports.reached_together', ['value' => '83.33%']))
        ->assertDontSeeText(__('monthly_reports.reached_together', ['value' => '70%']))
        ->assertDontSeeText(__('monthly_reports.reached_together', ['value' => '50%']));
});

test('a target of one center shows no shared line', function () {
    $report = mrsReport(mrsRow());
    $line = mrsLine($report);

    mrsPage($report)->assertDontSeeHtml('data-shared-target="'.$line->id.'"')
        ->assertDontSeeText(__('monthly_reports.reached_together_none'));
});

test('a count line shows the month against its monthly share and the year so far with this month', function () {
    $row = mrsRow();
    $september = mrsReport($row, '2026-09-01', MonthlyReportStatus::Validated);
    $report = mrsReport($row);
    $line = mrsLine($report, ['measure' => IndicatorMeasure::Numeric]);
    $target = $line->shares->first()->plan_indicator_id;

    Activity::withoutRecording(function () use ($line, $september, $target): void {
        $line->forceFill(['value' => 5])->save();
        Report::factory()->create([
            'plan_indicator_id' => $target,
            'status' => ReportStatus::Approved,
            'monthly_report_id' => $september->id,
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'planned_date' => '2026-09-30',
            'value' => 30,
        ]);
    });

    $page = mrsPage($report);
    $context = $page->instance()->lineContext[$line->id];

    expect($context['share'])->toBe(10.0)
        ->and($context['vsShare'])->toBe(50.0)
        ->and($context['ytd'])->toBe(35.0)
        ->and($context['behind'])->toBeTrue();

    $page->assertSee(__('monthly_reports.below_monthly_share', ['percent' => 50]))
        ->assertSeeHtml('data-year-so-far');
});
