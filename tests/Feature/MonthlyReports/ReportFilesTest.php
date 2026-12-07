<?php

use App\Actions\MonthlyReports\DeleteMonthlyReportFile;
use App\Actions\MonthlyReports\SaveMonthlyReportFile;
use App\Actions\MonthlyReports\SubmitMonthlyReport;
use App\Actions\ProgramTemplates\ApplyProgramTemplate;
use App\Actions\ProgramTemplates\DuplicateProgramTemplate;
use App\Actions\ReportTemplates\StartReportTemplate;
use App\Enums\ActivityStatus;
use App\Enums\MonthlyReportStatus;
use App\Models\Activity;
use App\Models\EvidenceType;
use App\Models\MealCoverageAssignment;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportActivityEntry;
use App\Models\MonthlyReportFile;
use App\Models\MonthlyReportLine;
use App\Models\MonthlyReportLineShare;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\ProgramTemplate;
use App\Models\Project;
use App\Models\ReportTemplate;
use App\Models\ReportTemplateLine;
use App\Support\Reporting\PlaceBridge;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
| Supporting files of a monthly report (Report Template Builder, Task 2.4):
| attached once for the whole report, at least one always, and one of each
| kind the template names.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-12-31 10:00:00');
    $city = insertHrCity('Aleppo');
    $ownerEmployee = insertHrEmployee(firstNameEn: 'Omar', lastNameEn: 'Owner');
    $this->owner = userWithRole('Public Relations', $ownerEmployee);
    $officerEmployee = insertHrEmployee(firstNameEn: 'Nour', lastNameEn: 'Officer');
    Activity::withoutRecording(fn () => MealCoverageAssignment::factory()->forCity($city)->create(['employee_id' => $officerEmployee]));
    $this->officer = userWithRole('MEAL', $officerEmployee);

    $project = Activity::withoutRecording(fn (): Project => Project::factory()->active()->create([
        'program_id' => Program::factory()->create()->id,
        'city_id' => $city,
        'center_id' => null,
        'user_id' => $ownerEmployee,
        'start_date' => '2026-10-01',
        'end_date' => '2026-12-31',
    ]));
    $this->template = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->confirmed()->create(['project_id' => $project->id]));
    $this->report = Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create(['project_id' => $project->id, 'report_template_id' => $this->template->id, 'period' => '2026-12-01']));
    $this->attendance = EvidenceType::factory()->create(['name_en' => 'Attendance sheet']);
    $this->photos = EvidenceType::factory()->create(['name_en' => 'Photos']);
});

/**
 * @return array<string, list<string>>
 */
function rfSubmitErrors(): array
{
    test()->actingAs(test()->owner);
    fillBeneficiaries(test()->report, withFile: false);

    try {
        app(SubmitMonthlyReport::class)->handle(test()->report->fresh(), MonthlyReportStatus::Draft);
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    return [];
}

function rfAttach(EvidenceType $type): MonthlyReportFile
{
    test()->actingAs(test()->owner);

    return app(SaveMonthlyReportFile::class)->handle(test()->report->fresh(), MonthlyReportStatus::Draft, $type->id, validUpload('evidence.pdf'));
}

function rfLineFile(EvidenceType $type): MonthlyReportFile
{
    $line = Activity::withoutRecording(function (): MonthlyReportLine {
        $line = MonthlyReportLine::factory()->create(['monthly_report_id' => test()->report->id, 'value' => 5]);
        MonthlyReportLineShare::factory()->create(['monthly_report_line_id' => $line->id, 'plan_indicator_id' => PlanIndicator::factory()->forProposal()->create(['project_id' => test()->report->project_id])->id, 'value' => 5]);

        return $line;
    });

    return MonthlyReportFile::factory()->create(['monthly_report_id' => test()->report->id, 'monthly_report_line_id' => $line->id, 'evidence_type_id' => $type->id]);
}

it('stores a report level file with no line and no entry', function () {
    $file = rfAttach($this->attendance);

    expect($file->monthly_report_line_id)->toBeNull()
        ->and($file->monthly_report_activity_entry_id)->toBeNull()
        ->and($file->evidence_type_id)->toBe($this->attendance->id);
    Storage::disk('local')->assertExists($file->path);
});

it('refuses to submit a report with no supporting file at all', function () {
    expect(rfSubmitErrors()['files'])->toBe([__('monthly_reports.supporting_file_required')]);

    rfAttach($this->attendance);
    $this->actingAs($this->owner);

    expect(app(SubmitMonthlyReport::class)->handle($this->report->fresh(), MonthlyReportStatus::Draft)->status)->toBe(MonthlyReportStatus::Submitted);
});

it('refuses to submit until each required kind has a file', function () {
    $this->template->requiredFileTypes()->attach([$this->attendance->id, $this->photos->id]);
    rfAttach($this->attendance);

    expect(rfSubmitErrors()['files'])->toBe([__('monthly_reports.supporting_file_kinds_required', ['types' => 'Photos'])]);

    rfAttach($this->photos);
    $this->actingAs($this->owner);

    expect(app(SubmitMonthlyReport::class)->handle($this->report->fresh(), MonthlyReportStatus::Draft)->status)->toBe(MonthlyReportStatus::Submitted);
});

it('counts a file already attached to a line as that kind, so a draft keeps its work', function () {
    $this->template->requiredFileTypes()->attach($this->attendance->id);
    rfLineFile($this->attendance);

    expect(rfSubmitErrors())->toBe([]);
});

it('no longer asks the lines of the template for their own evidence', function () {
    rfAttach($this->attendance);
    $line = rfLineFile($this->attendance)->line;
    $templateLine = Activity::withoutRecording(fn () => ReportTemplateLine::factory()->confirmed()->create([
        'report_template_id' => $this->template->id,
        'plan_indicator_id' => $line->shares->first()->plan_indicator_id,
    ]));
    $templateLine->evidenceTypes()->attach($this->photos->id);
    MonthlyReportFile::query()->where('monthly_report_line_id', $line->id)->delete();

    expect(rfSubmitErrors())->not->toHaveKey('lines');
});

it('still wants a file on every completed activity entry', function () {
    rfAttach($this->attendance);
    $entry = Activity::withoutRecording(fn (): MonthlyReportActivityEntry => MonthlyReportActivityEntry::factory()->create([
        'monthly_report_id' => $this->report->id,
        'status' => ActivityStatus::Completed,
    ]));

    expect(rfSubmitErrors()['activities'])->toBe([__('monthly_reports.activity_evidence_required')]);

    MonthlyReportFile::factory()->create(['monthly_report_id' => $this->report->id, 'monthly_report_activity_entry_id' => $entry->id]);

    expect(rfSubmitErrors())->not->toHaveKey('activities');
});

it('does not count a file of an activity entry as a supporting file', function () {
    $entry = Activity::withoutRecording(fn (): MonthlyReportActivityEntry => MonthlyReportActivityEntry::factory()->create([
        'monthly_report_id' => $this->report->id,
        'status' => ActivityStatus::Completed,
    ]));
    MonthlyReportFile::factory()->create(['monthly_report_id' => $this->report->id, 'monthly_report_activity_entry_id' => $entry->id]);

    expect(rfSubmitErrors()['files'])->toBe([__('monthly_reports.supporting_file_required')]);
});

it('lists the required kinds on the page, attaches one report level and deletes it', function () {
    $this->travelBack();
    $this->template->requiredFileTypes()->attach($this->attendance->id);

    $page = Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $this->report])
        ->assertSeeHtml('data-supporting-files')
        ->assertSeeHtml('data-supporting-kind="'.$this->attendance->id.'"')
        ->assertSeeText('Attendance sheet')
        ->call('openReportFileModal', $this->attendance->id)
        ->assertSet('newFileTypeId', (string) $this->attendance->id)
        ->set('newFile', validUpload('evidence.pdf'))
        ->call('saveFile')
        ->assertHasNoErrors();

    $file = MonthlyReportFile::query()->sole();

    expect($file->monthly_report_line_id)->toBeNull()
        ->and($file->monthly_report_activity_entry_id)->toBeNull()
        ->and($file->evidence_type_id)->toBe($this->attendance->id);

    $page->assertSeeHtml('data-supporting-file="'.$file->id.'"')
        ->assertSeeHtml(route('monthly-reports.files.download', [$this->report, $file]))
        ->call('confirmDeleteFile', $file->id)
        ->call('deleteFile')
        ->assertHasNoErrors();

    expect(MonthlyReportFile::query()->count())->toBe(0);
});

it('lets another file of any kind be attached report level', function () {
    $this->travelBack();
    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $this->report])
        ->call('openReportFileModal')
        ->assertSet('newFileTypeId', '')
        ->set('newFileTypeId', (string) $this->photos->id)
        ->set('newFile', validUpload('evidence.pdf'))
        ->call('saveFile')
        ->assertHasNoErrors();

    expect(MonthlyReportFile::query()->sole()->evidence_type_id)->toBe($this->photos->id);
});

it('keeps report level files to the preparer of a draft', function () {
    $this->actingAs($this->officer);

    expect(fn () => app(SaveMonthlyReportFile::class)->handle($this->report->fresh(), MonthlyReportStatus::Draft, $this->attendance->id, validUpload('evidence.pdf')))
        ->toThrow(AuthorizationException::class);

    $file = rfAttach($this->attendance);
    Activity::withoutRecording(fn () => $this->report->forceFill(['status' => MonthlyReportStatus::Submitted, 'submitted_at' => now(), 'submitted_by' => $this->owner->id, 'prepared_by' => $this->owner->id])->save());
    $this->actingAs($this->officer);

    expect(fn () => app(DeleteMonthlyReportFile::class)->handle($this->report->fresh(), MonthlyReportStatus::Submitted, $file->id))
        ->toThrow(AuthorizationException::class);

    Livewire::actingAs($this->officer)->test('pages::monthly-reports.show', ['monthlyReport' => $this->report])
        ->call('openReportFileModal')
        ->assertForbidden();
});

it('lets the MEAL Manager choose the kinds on a program template, keeps at least one and marks it unapplied', function () {
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create());
    $page = Livewire::actingAs(mealManager())->test('pages::report-templates.library.show', ['programTemplate' => $programTemplate])
        ->call('startEditing')
        ->assertSeeHtml('data-test="program-template-supporting-files"')
        ->call('toggleFileType', $this->attendance->id)
        ->call('toggleFileType', $this->photos->id);

    $fresh = $programTemplate->fresh();

    expect($fresh->requiredFileTypes()->pluck('evidence_types.id')->sort()->values()->all())->toBe([$this->attendance->id, $this->photos->id])
        ->and($fresh->has_unapplied_changes)->toBeTrue();

    $page->call('toggleFileType', $this->attendance->id)->call('toggleFileType', $this->photos->id);

    expect($programTemplate->fresh()->requiredFileTypes()->pluck('evidence_types.id')->all())->toBe([$this->photos->id]);
});

it('renders a new ticked checkbox when the last kind of a program template cannot be unticked', function () {
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create());
    $programTemplate->requiredFileTypes()->attach($this->photos->id);
    $keyOf = function (string $html): string {
        preg_match('/wire:key="(pt-file-type-'.$this->photos->id.'[^"]*)"/', $html, $match);

        return $match[1] ?? '';
    };

    $page = Livewire::actingAs(mealManager())->test('pages::report-templates.library.show', ['programTemplate' => $programTemplate])->call('startEditing');
    $before = $keyOf($page->html());

    $page->call('toggleFileType', $this->photos->id);

    expect($before)->not->toBe('')
        ->and($keyOf($page->html()))->not->toBe($before)
        ->and($programTemplate->fresh()->requiredFileTypes()->pluck('evidence_types.id')->all())->toBe([$this->photos->id]);
});

it('keeps the supporting files of a program template read only for everyone but the MEAL Manager', function () {
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create());
    $programTemplate->requiredFileTypes()->attach($this->attendance->id);

    Livewire::actingAs($this->officer)->test('pages::report-templates.library.show', ['programTemplate' => $programTemplate])
        ->assertSee('Attendance sheet')
        ->call('toggleFileType', $this->photos->id)
        ->assertForbidden();

    expect($programTemplate->fresh()->requiredFileTypes()->count())->toBe(1);
});

it('carries the kinds to running report templates only when asked', function () {
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create());
    $programTemplate->requiredFileTypes()->attach([$this->attendance->id, $this->photos->id]);
    $running = Activity::withoutRecording(fn (): ReportTemplate => ReportTemplate::factory()->create([
        'program_id' => $programTemplate->program_id, 'program_template_id' => $programTemplate->id,
    ]));
    $running->requiredFileTypes()->attach($this->attendance->id);
    $this->actingAs(mealManager());

    app(ApplyProgramTemplate::class)->handle($programTemplate, false);

    expect($running->requiredFileTypes()->count())->toBe(1);

    expect(app(ApplyProgramTemplate::class)->handle($programTemplate, true))->toBe(1);
    expect($running->requiredFileTypes()->pluck('evidence_types.id')->sort()->values()->all())->toBe([$this->attendance->id, $this->photos->id]);
});

it('copies the kinds into a report template started from a program template, and into a duplicate', function () {
    $fixture = placementFixture();
    $place = collect(app(PlaceBridge::class)->placesOfProposal($fixture['proposals'][0]))->first();
    $from = ProgramTemplate::factory()->create(['program_id' => $fixture['program']->id]);
    $from->requiredFileTypes()->attach($this->photos->id);

    $this->actingAs(mealManager());
    $template = app(StartReportTemplate::class)->handle($fixture['proposals'][0], $place, $from, [$fixture['targets'][0]->id]);
    $copy = app(DuplicateProgramTemplate::class)->handle($from);

    expect($template->requiredFileTypes()->pluck('evidence_types.id')->all())->toBe([$this->photos->id])
        ->and($copy->requiredFileTypes()->pluck('evidence_types.id')->all())->toBe([$this->photos->id]);
});

it('ignores a required kind that was deactivated, so the draft can still be submitted', function () {
    $this->template->requiredFileTypes()->attach([$this->attendance->id, $this->photos->id]);
    rfAttach($this->attendance);
    $this->photos->forceFill(['is_active' => false])->save();

    expect(rfSubmitErrors())->toBe([]);

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $this->report])
        ->assertSeeHtml('data-supporting-kind="'.$this->attendance->id.'"')
        ->assertDontSeeHtml('data-supporting-kind="'.$this->photos->id.'"');
});

it('keeps a switched off kind visible on the library page so it can be unticked', function () {
    $programTemplate = Activity::withoutRecording(fn (): ProgramTemplate => ProgramTemplate::factory()->create());
    $programTemplate->requiredFileTypes()->attach([$this->attendance->id, $this->photos->id]);
    $this->photos->forceFill(['is_active' => false])->save();

    Livewire::actingAs(mealManager())->test('pages::report-templates.library.show', ['programTemplate' => $programTemplate])
        ->call('startEditing')
        ->assertSeeHtml('data-test="file-type-switched-off"')
        ->call('toggleFileType', $this->photos->id);

    expect($programTemplate->fresh()->requiredFileTypes()->pluck('evidence_types.id')->all())->toBe([$this->attendance->id]);
});

it('marks a missing kind only while the report is a draft', function () {
    $this->template->requiredFileTypes()->attach($this->attendance->id);

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $this->report])
        ->assertSeeHtml('data-supporting-kind-missing');

    Activity::withoutRecording(fn () => $this->report->forceFill(['status' => MonthlyReportStatus::Submitted, 'submitted_at' => now(), 'submitted_by' => $this->owner->id, 'prepared_by' => $this->owner->id])->save());

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $this->report])
        ->assertDontSeeHtml('data-supporting-kind-missing');
});

it('shows the still-needed line of the progress panel only while the report is a draft', function () {
    $this->template->requiredFileTypes()->attach($this->attendance->id);
    rfLineFile($this->photos);

    Livewire::actingAs($this->owner)->test('pages::monthly-reports.show', ['monthlyReport' => $this->report])
        ->assertSeeHtml('data-still-needed');

    Activity::withoutRecording(fn () => $this->report->forceFill(['status' => MonthlyReportStatus::Submitted, 'submitted_at' => now(), 'submitted_by' => $this->owner->id, 'prepared_by' => $this->owner->id])->save());

    foreach ([$this->owner, $this->officer] as $viewer) {
        Livewire::actingAs($viewer)->test('pages::monthly-reports.show', ['monthlyReport' => $this->report])
            ->assertDontSeeHtml('data-still-needed');
    }
});
