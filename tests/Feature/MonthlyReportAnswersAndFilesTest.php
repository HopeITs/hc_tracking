<?php

use App\Actions\MonthlyReports\DeleteMonthlyReport;
use App\Actions\MonthlyReports\DeleteMonthlyReportFile;
use App\Actions\MonthlyReports\SaveMonthlyReportAnswers;
use App\Actions\MonthlyReports\SaveMonthlyReportFile;
use App\Actions\MonthlyReports\SubmitMonthlyReport;
use App\Actions\ReportTemplates\SaveReportTemplateQuestion;
use App\Actions\ReportTemplates\SetReportTemplateQuestionActive;
use App\Enums\IndicatorCollector;
use App\Enums\MonthlyReportStatus;
use App\Models\Activity;
use App\Models\EvidenceType;
use App\Models\LibraryIndicator;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportAnswer;
use App\Models\MonthlyReportFieldValue;
use App\Models\MonthlyReportFile;
use App\Models\MonthlyReportLine;
use App\Models\MonthlyReportLineShare;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateField;
use App\Models\ReportTemplateLine;
use App\Models\ReportTemplateQuestion;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| Narrative answers and typed evidence files of a monthly report (contracts
| §13, §13.1 item 3, §16; D-42, D-43a).
*/

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-12-31 10:00:00');
    $this->city = insertHrCity('Aleppo');
    $this->ownerEmployee = insertHrEmployee(firstNameEn: 'Omar', lastNameEn: 'Owner');
    $this->owner = userWithRole('Public Relations', $this->ownerEmployee);
    $this->officerEmployee = insertHrEmployee(firstNameEn: 'Nour', lastNameEn: 'Officer');
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($this->city)->create(['employee_id' => $this->officerEmployee]));
    $this->officer = userWithRole('MEAL', $this->officerEmployee);

    $this->row = placeRowFrom([
        'program_id' => Program::factory()->create()->id,
        'city_id' => $this->city,
        'city_wide' => true,
        'user_id' => $this->ownerEmployee,
        'start_date' => '2026-10-01',
        'end_date' => '2026-12-31',
    ], 'active');
    $this->template = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->confirmed()->forPlace($this->row->place(), $this->row->proposal)->create());
    $this->evidenceType = EvidenceType::factory()->create();
});

function mafReport(string $month = '2026-12-01'): MonthlyReport
{
    return Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create(['report_template_id' => test()->template->id, 'period' => $month]));
}

/**
 * A filled count line whose template line requires the given evidence types.
 *
 * @param  list<int>  $requiredTypeIds
 */
function mafLine(MonthlyReport $report, array $requiredTypeIds = [], IndicatorCollector $enteredBy = IndicatorCollector::ProjectTeam): MonthlyReportLine
{
    return Activity::withoutRecording(function () use ($report, $requiredTypeIds, $enteredBy): MonthlyReportLine {
        $library = LibraryIndicator::factory()->create();
        $target = PlanIndicator::factory()->forProposal(test()->row->proposal)->create(['proposal_location_id' => test()->row->id]);
        $templateLine = ReportTemplateLine::factory()->confirmed()->create(['report_template_id' => test()->template->id, 'plan_indicator_id' => $target->id]);
        $templateLine->evidenceTypes()->attach($requiredTypeIds);
        $line = MonthlyReportLine::factory()->create([
            'monthly_report_id' => $report->id,
            'library_indicator_id' => $library->id,
            'entered_by' => $enteredBy,
            'value' => 5,
        ]);
        MonthlyReportLineShare::factory()->create(['monthly_report_line_id' => $line->id, 'plan_indicator_id' => $target->id, 'value' => 5]);

        return $line;
    });
}

function mafUpload(MonthlyReport $report, ?int $lineId = null, ?int $entryId = null, ?int $typeId = null, MonthlyReportStatus $expected = MonthlyReportStatus::Draft): MonthlyReportFile
{
    test()->actingAs($expected === MonthlyReportStatus::Draft ? test()->owner : test()->officer);

    return app(SaveMonthlyReportFile::class)->handle($report->fresh(), $expected, $typeId ?? test()->evidenceType->id, validUpload('evidence.pdf'), $lineId, $entryId);
}

/**
 * @return array<string, list<string>>
 */
function mafErrors(Closure $callback): array
{
    try {
        $callback();
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    throw new RuntimeException('Expected a validation error.');
}

it('copies the question text into the answer', function () {
    $question = ReportTemplateQuestion::factory()->create(['report_template_id' => $this->template->id, 'text_ar' => 'ما أبرز الإنجازات؟']);
    $report = mafReport();
    $this->actingAs($this->owner);

    app(SaveMonthlyReportAnswers::class)->handle($report, MonthlyReportStatus::Draft, [['question_id' => $question->id, 'answer' => '  Three sessions held.  ']]);
    $question->update(['text_ar' => 'سؤال معدَّل']);

    $answer = MonthlyReportAnswer::query()->sole();
    expect($answer->question_text)->toBe('ما أبرز الإنجازات؟')
        ->and($answer->answer)->toBe('Three sessions held.');
});

it('asks quarter-end questions only in quarter-end months', function () {
    $monthly = ReportTemplateQuestion::factory()->create(['report_template_id' => $this->template->id]);
    $quarterly = ReportTemplateQuestion::factory()->quarterEnd()->create(['report_template_id' => $this->template->id]);
    ReportTemplateQuestion::factory()->inactive()->create(['report_template_id' => $this->template->id]);

    expect(SaveMonthlyReportAnswers::questions(mafReport('2026-11-01'))->pluck('id')->all())->toBe([$monthly->id])
        ->and(SaveMonthlyReportAnswers::questions(mafReport('2026-12-01'))->pluck('id')->all())->toBe([$monthly->id, $quarterly->id]);

    $this->actingAs($this->owner);
    expect(fn () => app(SaveMonthlyReportAnswers::class)->handle(MonthlyReport::query()->where('period', '2026-11-01')->sole(), MonthlyReportStatus::Draft, [['question_id' => $quarterly->id, 'answer' => 'x']]))
        ->toThrow(ModelNotFoundException::class);
});

it('rejects a question of another place and refuses a user outside the preparer side', function () {
    $foreign = ReportTemplateQuestion::factory()->create(['report_template_id' => templateAtRow(placeRow())->id]);
    $report = mafReport();

    $this->actingAs($this->owner);
    expect(fn () => app(SaveMonthlyReportAnswers::class)->handle($report, MonthlyReportStatus::Draft, [['question_id' => $foreign->id, 'answer' => 'x']]))
        ->toThrow(ModelNotFoundException::class);

    $this->actingAs($this->officer);
    expect(fn () => app(SaveMonthlyReportAnswers::class)->handle($report, MonthlyReportStatus::Draft, []))->toThrow(AuthorizationException::class);
});

/**
 * The monthly report page as the given user (the owner by default).
 */
function mafPage(MonthlyReport $report, ?User $as = null): Testable
{
    return Livewire::actingAs($as ?? test()->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $report->fresh()]);
}

it('saves answers sent as one whole array and refuses an over-long one with a readable message', function () {
    $question = ReportTemplateQuestion::factory()->create(['report_template_id' => $this->template->id]);
    $report = mafReport();
    $message = __('monthly_reports.answer_too_long', ['max' => 5000]);

    $page = mafPage($report)->set('answers', [(string) $question->id => 'All went well'])->assertHasNoErrors();
    expect(MonthlyReportAnswer::query()->sole()->answer)->toBe('All went well');

    $page->set('answers.'.$question->id, str_repeat('a', 5001))
        ->assertHasErrors(['answers.'.$question->id => $message])
        ->assertSee($message);
    expect(MonthlyReportAnswer::query()->sole()->answer)->toBe('All went well');
});

it('asks a new question in a draft at once and hides a switched-off one', function () {
    $kept = ReportTemplateQuestion::factory()->create(['report_template_id' => $this->template->id, 'text_ar' => 'سؤال باقٍ']);
    $switched = ReportTemplateQuestion::factory()->create(['report_template_id' => $this->template->id, 'text_ar' => 'سؤال سيتوقف']);
    $report = mafReport();

    $switched->forceFill(['is_active' => false])->save();
    $added = ReportTemplateQuestion::factory()->create(['report_template_id' => $this->template->id, 'text_ar' => 'سؤال جديد', 'sort_order' => 9]);

    mafPage($report)
        ->assertSeeTextInOrder(['سؤال باقٍ', 'سؤال جديد'])
        ->assertDontSeeText('سؤال سيتوقف')
        ->assertSet('answers', [$kept->id => '', $added->id => '']);
});

it('keeps a typed draft answer while its question is off and shows it again when switched on', function () {
    $question = ReportTemplateQuestion::factory()->create(['report_template_id' => $this->template->id, 'text_ar' => 'سؤال يتوقف ثم يعود']);
    $report = mafReport();
    $this->actingAs($this->owner);
    app(SaveMonthlyReportAnswers::class)->handle($report, MonthlyReportStatus::Draft, [['question_id' => $question->id, 'answer' => 'Two groups started.']]);

    $question->forceFill(['is_active' => false])->save();
    mafPage($report)->assertDontSeeText('سؤال يتوقف ثم يعود')->assertSet('answers', []);
    expect(MonthlyReportAnswer::query()->sole()->answer)->toBe('Two groups started.');

    $question->forceFill(['is_active' => true])->save();
    mafPage($report)->assertSeeText('سؤال يتوقف ثم يعود')->assertSet('answers.'.$question->id, 'Two groups started.');
});

it('asks a new quarter-end question in a draft only in a quarter-end month', function () {
    ReportTemplateQuestion::factory()->quarterEnd()->create(['report_template_id' => $this->template->id, 'text_ar' => 'سؤال نهاية الربع']);

    mafPage(mafReport('2026-11-01'))->assertDontSeeText('سؤال نهاية الربع');
    mafPage(mafReport('2026-12-01'))->assertSeeText('سؤال نهاية الربع')->assertSeeText(__('monthly_reports.quarter_end_question'));
});

it('keeps the stored answers and question text of a submitted or validated report when the template changes', function (string $state) {
    $first = ReportTemplateQuestion::factory()->create(['report_template_id' => $this->template->id, 'text_ar' => 'السؤال الأول كما أُجيب', 'sort_order' => 1]);
    $second = ReportTemplateQuestion::factory()->create(['report_template_id' => $this->template->id, 'text_ar' => 'السؤال الثاني كما أُجيب', 'sort_order' => 2]);
    ReportTemplateQuestion::factory()->create(['report_template_id' => $this->template->id, 'text_ar' => 'سؤال بلا جواب', 'sort_order' => 3]);
    $report = Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->{$state}()->create(['report_template_id' => $this->template->id, 'period' => '2026-12-01']));
    MonthlyReportAnswer::factory()->create(['monthly_report_id' => $report->id, 'report_template_question_id' => null, 'question_text' => 'سؤال حُذف لاحقاً', 'answer' => 'Answer to a removed question.']);
    MonthlyReportAnswer::factory()->create(['monthly_report_id' => $report->id, 'report_template_question_id' => $second->id, 'question_text' => 'السؤال الثاني كما أُجيب', 'answer' => 'Second answer.']);
    MonthlyReportAnswer::factory()->create(['monthly_report_id' => $report->id, 'report_template_question_id' => $first->id, 'question_text' => 'السؤال الأول كما أُجيب', 'answer' => 'First answer.']);

    $this->actingAs(mealManager());
    app(SaveReportTemplateQuestion::class)->handle($this->template, $first->id, ['text_ar' => 'نص معدَّل بعد الإرسال', 'frequency' => 'monthly']);
    app(SetReportTemplateQuestionActive::class)->handle($this->template, $second->id, false);
    app(SaveReportTemplateQuestion::class)->handle($this->template, null, ['text_ar' => 'سؤال أُضيف بعد الإرسال', 'frequency' => 'monthly']);
    expect($first->fresh()->text_ar)->toBe('نص معدَّل بعد الإرسال')
        ->and($second->fresh()->is_active)->toBeFalse();

    mafPage($report, $this->officer)
        ->assertSeeTextInOrder(['السؤال الأول كما أُجيب', 'First answer.', 'السؤال الثاني كما أُجيب', 'Second answer.', 'سؤال حُذف لاحقاً', 'Answer to a removed question.'])
        ->assertDontSeeText('نص معدَّل بعد الإرسال')
        ->assertDontSeeText('سؤال أُضيف بعد الإرسال')
        ->assertDontSeeText('سؤال بلا جواب')
        ->assertDontSeeHtml('wire:model.live.blur="answers.');
})->with(['submitted', 'validated']);

it('stores an evidence file on a line', function () {
    $report = mafReport();
    $line = mafLine($report);

    $file = mafUpload($report, lineId: $line->id);

    expect($file->monthly_report_line_id)->toBe($line->id)
        ->and($file->uploaded_by)->toBe($this->owner->id)
        ->and($file->encryption_key_id)->not->toBeNull();
    Storage::disk('local')->assertExists($file->path);
});

it('rejects a file on another report\'s line, an inactive type and a line plus an entry', function () {
    $report = mafReport();
    $otherLine = mafLine(mafReport('2026-11-01'));
    $line = mafLine($report);

    expect(fn () => mafUpload($report, lineId: $otherLine->id))->toThrow(ModelNotFoundException::class);

    $inactive = EvidenceType::factory()->inactive()->create();
    expect(mafErrors(fn () => mafUpload($report, lineId: $line->id, typeId: $inactive->id))['evidence_type_id'])->toBe([__('monthly_reports.evidence_type_inactive')])
        ->and(mafErrors(fn () => mafUpload($report, lineId: $line->id, entryId: 1))['file'])->toBe([__('monthly_reports.file_scope')])
        ->and(MonthlyReportFile::query()->count())->toBe(0);
});

it('lets the manager attach to manager lines only and the validator to meal lines only', function () {
    $report = mafReport();
    $mealLine = mafLine($report, enteredBy: IndicatorCollector::Meal);
    $managerLine = mafLine($report);

    expect(fn () => mafUpload($report, lineId: $mealLine->id))->toThrow(AuthorizationException::class);

    Activity::withoutRecording(fn () => $report->forceFill(['status' => MonthlyReportStatus::Submitted, 'submitted_at' => now(), 'submitted_by' => $this->owner->id, 'prepared_by' => $this->owner->id])->save());

    expect(fn () => mafUpload($report, lineId: $managerLine->id, expected: MonthlyReportStatus::Submitted))->toThrow(AuthorizationException::class)
        ->and(mafUpload($report, lineId: $mealLine->id, expected: MonthlyReportStatus::Submitted)->monthly_report_line_id)->toBe($mealLine->id);
});

it('blocks submit until every kind the template requires is attached, not per line', function () {
    $second = EvidenceType::factory()->create();
    $this->template->requiredFileTypes()->attach([$this->evidenceType->id, $second->id]);
    $report = mafReport();
    $line = mafLine($report, [$second->id]);
    mafLine($report, [$second->id], IndicatorCollector::Meal);
    mafUpload($report, lineId: $line->id);

    $this->actingAs($this->owner);
    fillBeneficiaries($report, withFile: false);
    $errors = mafErrors(fn () => app(SubmitMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Draft));
    expect($errors['files'])->toBe([__('monthly_reports.supporting_file_kinds_required', ['types' => $second->localizedName()])]);

    mafUpload($report, typeId: $second->id);
    $this->actingAs($this->owner);
    expect(app(SubmitMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Draft)->status)->toBe(MonthlyReportStatus::Submitted);
});

it('deletes a file from disk only after commit', function () {
    $report = mafReport();
    $file = mafUpload($report, lineId: mafLine($report)->id);
    $this->actingAs($this->owner);

    DB::beginTransaction();
    app(DeleteMonthlyReportFile::class)->handle($report->fresh(), MonthlyReportStatus::Draft, $file->id);
    Storage::disk('local')->assertExists($file->path);
    DB::commit();

    Storage::disk('local')->assertMissing($file->path);
    expect(MonthlyReportFile::query()->count())->toBe(0);
});

it('refuses to delete another report\'s file and removes the files of a deleted draft', function () {
    $report = mafReport();
    // A month not started yet: a started month with lines is never deleted.
    $other = mafReport('2027-01-01');
    $foreign = mafUpload($other, lineId: mafLine($other)->id);
    $this->actingAs($this->owner);

    expect(fn () => app(DeleteMonthlyReportFile::class)->handle($report->fresh(), MonthlyReportStatus::Draft, $foreign->id))->toThrow(ModelNotFoundException::class);

    app(DeleteMonthlyReport::class)->handle($other->fresh(), MonthlyReportStatus::Draft);

    Storage::disk('local')->assertMissing($foreign->path);
    expect(MonthlyReportFile::query()->count())->toBe(0);
});

it('sends only the questions and fields active when sent, and keeps a sent report as it was', function () {
    $active = ReportTemplateQuestion::factory()->create(['report_template_id' => $this->template->id]);
    $switchedOff = ReportTemplateQuestion::factory()->create(['report_template_id' => $this->template->id]);
    $keptField = ReportTemplateField::factory()->create(['report_template_id' => $this->template->id, 'is_required' => false]);
    $removedField = ReportTemplateField::factory()->create(['report_template_id' => $this->template->id, 'is_required' => false]);
    $report = mafReport();
    $this->actingAs($this->owner);
    app(SaveMonthlyReportAnswers::class)->handle($report, MonthlyReportStatus::Draft, [
        ['question_id' => $active->id, 'answer' => 'Kept answer.'],
        ['question_id' => $switchedOff->id, 'answer' => 'Dropped answer.'],
    ]);
    foreach ([$keptField, $removedField] as $field) {
        MonthlyReportFieldValue::factory()->create(['monthly_report_id' => $report->id, 'report_template_field_id' => $field->id, 'value' => 'Value of '.$field->id]);
    }
    $switchedOff->forceFill(['is_active' => false])->save();
    $removedField->forceFill(['removed_from' => '2026-12-01'])->save();

    fillBeneficiaries($report);
    app(SubmitMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Draft);

    expect($report->answers()->pluck('answer')->all())->toBe(['Kept answer.'])
        ->and($report->fieldValues()->pluck('report_template_field_id')->all())->toBe([$keptField->id]);

    $active->forceFill(['is_active' => false])->save();

    expect($report->answers()->pluck('answer')->all())->toBe(['Kept answer.']);
    mafPage($report, $this->officer)->assertSeeText('Kept answer.')->assertDontSeeText('Dropped answer.');
});
