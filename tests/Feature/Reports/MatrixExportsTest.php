<?php

use App\Enums\BeneficiaryKind;
use App\Enums\ProposalStatus;
use App\Models\Activity;
use App\Models\Donor;
use App\Models\Indicator;
use App\Models\LibraryIndicator;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportBeneficiary;
use App\Models\MonthlyReportLine;
use App\Models\MonthlyReportLineShare;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\Report;
use App\Models\ReportTemplate;
use App\Models\User;
use App\Support\Reporting\MatrixExcelExport;
use App\Support\Reporting\MatrixPdfExport;
use App\Support\Reporting\ReportPlace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;

use function Livewire\invade;

/*
| Task 3.2: the Excel and PDF downloads of the Monthly Matrix carry the very
| rows of the CSV (one exportTable()), under the same gate and the same
| ten-a-minute limit. One center, one indicator: 10 + 20 validated in Jul, Aug.
*/

beforeEach(function () {
    $this->travelTo('2026-11-15 10:00:00');

    Activity::withoutRecording(function (): void {
        $city = insertHrCity('Aleppo', 'حلب');
        $program = Program::factory()->create(['name_en' => 'Education']);
        $center = insertHrCenter($city, 'Center One', 'المركز الأول');
        $library = LibraryIndicator::factory()->create(['name_en' => 'Children enrolled', 'name_ar' => 'الأطفال المسجلون']);
        $proposal = Proposal::factory()->create([
            'name' => 'Grant Alpha',
            'donor_id' => Donor::factory()->create()->id,
            'status' => ProposalStatus::Active,
            'actual_date_begin' => '2026-01-01',
            'actual_date_end' => '2026-12-31',
        ]);
        $place = new ReportPlace($city, $program->id, $center, false);
        $template = ReportTemplate::factory()->confirmed()->forPlace($place, $proposal)->create();
        $indicator = Indicator::factory()->create(['library_indicator_id' => $library->id, 'measure' => $library->measure]);
        $target = PlanIndicator::factory()->forProposal($proposal)->create([
            'indicator_id' => $indicator->id, 'target' => '100',
            'city_id' => $city, 'program_id' => $program->id, 'center_id' => $center, 'city_wide' => false,
        ]);

        foreach (['2026-07' => 10, '2026-08' => 20] as $month => $value) {
            $report = MonthlyReport::factory()->validated()->create(['project_id' => null, 'report_template_id' => $template->id, 'period' => $month.'-01']);
            MonthlyReportBeneficiary::factory()->create(['monthly_report_id' => $report->id, 'kind' => BeneficiaryKind::Completed, 'male' => 4, 'female' => 6, 'with_disability' => 2]);
            MonthlyReportBeneficiary::factory()->create(['monthly_report_id' => $report->id, 'kind' => BeneficiaryKind::Reached, 'male' => 7, 'female' => 9, 'with_disability' => 1]);
            $line = MonthlyReportLine::factory()->create(['monthly_report_id' => $report->id, 'library_indicator_id' => $library->id, 'value' => $value]);
            $share = MonthlyReportLineShare::factory()->create(['monthly_report_line_id' => $line->id, 'plan_indicator_id' => $target->id, 'value' => $value]);
            Report::factory()->create([
                'plan_indicator_id' => $target->id, 'status' => $report->status->mirrorStatus(),
                'planned_date' => $month.'-28', 'period_start' => $month.'-01', 'period_end' => $month.'-28',
                'monthly_report_id' => $report->id, 'monthly_report_line_share_id' => $share->id, 'value' => $value,
            ]);
        }

        $this->mxx = compact('city', 'library');
    });
});

function mxxPage(array $query = []): Testable
{
    return Livewire::actingAs(userWithRole('MEAL'))
        ->withQueryParams($query + ['from' => '2026-07', 'to' => '2026-08'])
        ->test('pages::reports.monthly-matrix');
}

/**
 * Every row of the downloaded workbook as a list of cell values.
 *
 * @return list<list<mixed>>
 */
function mxxWorkbook(Testable $page, int $sheetNumber = 1): array
{
    $path = tempnam(sys_get_temp_dir(), 'mxx').'.xlsx';
    file_put_contents($path, base64_decode((string) data_get($page->effects, 'download.content')));

    $reader = new Reader;
    $reader->open($path);
    $rows = [];

    foreach ($reader->getSheetIterator() as $index => $sheet) {
        if ($index !== $sheetNumber) {
            continue;
        }

        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = $row->toArray();
        }
    }

    $reader->close();
    unlink($path);

    return $rows;
}

/**
 * The sheet names of the downloaded workbook.
 *
 * @return list<string>
 */
function mxxSheetNames(Testable $page): array
{
    $path = tempnam(sys_get_temp_dir(), 'mxs').'.xlsx';
    file_put_contents($path, base64_decode((string) data_get($page->effects, 'download.content')));

    $reader = new Reader;
    $reader->open($path);
    $names = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        $names[] = $sheet->getName();
    }

    $reader->close();
    unlink($path);

    return $names;
}

test('the beneficiaries section carries the same figures as the page block in CSV, Excel and PDF', function () {
    $instance = mxxPage()->instance();
    $page = $instance->beneficiaryGroups;
    $section = invade($instance)->exportBeneficiaries();
    $overall = $page['overall'];
    $expected = [(string) $overall['completed']['male'], (string) $overall['completed']['female'], (string) $overall['completed']['total'], (string) $overall['completed']['with_disability'], (string) $overall['reached']['male'], (string) $overall['reached']['female'], (string) $overall['reached']['total'], (string) $overall['reached']['with_disability']];

    expect($overall['completed']['total'])->toBe(20)
        ->and($section['rows'][0])->toBe([__('reports.matrix.beneficiaries_all_groups'), ...$expected])
        ->and($section['rows'])->toHaveCount(1 + count($page['groups']))
        ->and($section['headings'])->toHaveCount(9);

    $csv = downloadedCsv(mxxPage()->call('exportCsv'));
    $titleAt = collect($csv)->search(fn (array $row): bool => $row[0] === __('reports.matrix.export.beneficiaries_title'));

    expect($titleAt)->not->toBeFalse()
        ->and($csv[$titleAt - 1])->toBe([null])
        ->and($csv[$titleAt + 1])->toBe($section['headings'])
        ->and($csv[$titleAt + 2])->toBe($section['rows'][0]);

    $excelPage = mxxPage()->call('exportExcel');
    $sheet = mxxWorkbook($excelPage, 2);

    expect(mxxSheetNames($excelPage))->toBe(['Sheet1', __('reports.matrix.export.beneficiaries_title')])
        ->and($sheet[0])->toBe($section['headings'])
        ->and($sheet[1][3])->toBe(20)
        ->and($sheet[1][0])->toBe(__('reports.matrix.beneficiaries_all_groups'));

    expect(MatrixPdfExport::html(invade($instance)->exportTable()))->toContain(__('reports.matrix.export.beneficiaries_title'))->toContain(__('reports.matrix.beneficiaries_all_groups'));
});

test('the sheet and headings are Arabic on an Arabic page', function () {
    $user = userWithRole('MEAL');
    $user->forceFill(['locale' => 'ar'])->save();
    app()->setLocale('ar');

    $page = Livewire::actingAs($user)->withQueryParams(['from' => '2026-07', 'to' => '2026-08'])->test('pages::reports.monthly-matrix')->call('exportExcel');

    expect(mxxSheetNames($page)[1])->toBe('المستفيدون ومن تم الوصول إليهم')
        ->and(mb_strlen(trans('reports.matrix.export.beneficiaries_title', [], 'ar')))->toBeLessThanOrEqual(31)
        ->and(mb_strlen(trans('reports.matrix.export.beneficiaries_title', [], 'en')))->toBeLessThanOrEqual(31)
        ->and(mxxWorkbook($page, 2)[0][0])->toBe(trans('reports.matrix.beneficiaries_group', [], 'ar'));
});

test('the section is left out when nothing tracks beneficiaries', function () {
    DB::table('monthly_report_beneficiaries')->delete();

    $page = mxxPage()->call('exportExcel');
    $instance = $page->instance();

    expect(invade($instance)->exportBeneficiaries()['rows'])->toBe([])
        ->and(invade($instance)->exportTable()['beneficiaries'])->toBeNull()
        ->and(mxxSheetNames($page))->toHaveCount(1)
        ->and(MatrixPdfExport::html(invade($instance)->exportTable()))->not->toContain(__('reports.matrix.export.beneficiaries_title'));
});

test('a program manager exports the beneficiaries of their own program only', function () {
    Activity::withoutRecording(function (): void {
        $employee = insertHrEmployee($this->mxx['city']);
        Program::query()->where('name_en', 'Education')->update(['manager_id' => $employee]);
        $this->mxxEmployee = $employee;

        $homs = insertHrCity('Homs', 'حمص');
        $programB = Program::factory()->create(['name_en' => 'Health', 'manager_id' => insertHrEmployee($homs)]);
        $centerB = insertHrCenter($homs, 'Center Two', 'المركز الثاني');
        $placeB = new ReportPlace($homs, $programB->id, $centerB, false);
        $proposalB = Proposal::factory()->create(['status' => ProposalStatus::Active, 'actual_date_begin' => '2026-01-01', 'actual_date_end' => '2026-12-31']);
        $templateB = ReportTemplate::factory()->confirmed()->forPlace($placeB, $proposalB)->create();
        PlanIndicator::factory()->forProposal($proposalB)->create([
            'indicator_id' => Indicator::factory()->create(['library_indicator_id' => $this->mxx['library']->id, 'measure' => $this->mxx['library']->measure])->id,
            'target' => '50', 'city_id' => $homs, 'program_id' => $programB->id, 'center_id' => $centerB, 'city_wide' => false,
        ]);
        $report = MonthlyReport::factory()->validated()->create(['project_id' => null, 'report_template_id' => $templateB->id, 'period' => '2026-07-01']);
        MonthlyReportBeneficiary::factory()->create(['monthly_report_id' => $report->id, 'kind' => BeneficiaryKind::Completed, 'male' => 111, 'female' => 222, 'with_disability' => 3]);
        MonthlyReportBeneficiary::factory()->create(['monthly_report_id' => $report->id, 'kind' => BeneficiaryKind::Reached, 'male' => 5, 'female' => 5, 'with_disability' => 0]);
    });

    $query = ['from' => '2026-07', 'to' => '2026-08'];
    $manager = Livewire::actingAs(userWithRole('Managers', $this->mxxEmployee))->withQueryParams($query)->test('pages::reports.monthly-matrix');
    $rows = invade($manager->instance())->exportBeneficiaries()['rows'];
    $csv = json_encode(downloadedCsv($manager->call('exportCsv')), JSON_UNESCAPED_UNICODE);
    $meal = mxxPage()->instance();

    expect(invade($meal)->exportBeneficiaries()['rows'][0][3])->toBe('353')
        ->and($rows[0][0])->toBe(__('reports.matrix.beneficiaries_all_groups'))
        ->and($rows[0][3])->toBe('20')
        ->and(collect($rows)->pluck(0)->all())->toContain('Education · Center One · Aleppo')->not->toContain('Center Two · Homs')
        ->and($csv)->toContain('Center One')->not->toContain('Center Two')->not->toContain('333');
});

test('the section is left out when the matrix has no rows, even with beneficiary figures in the window', function () {
    $centerB = Activity::withoutRecording(function (): int {
        $centerB = insertHrCenter($this->mxx['city'], 'Center Two', 'المركز الثاني');
        $place = new ReportPlace($this->mxx['city'], Program::query()->where('name_en', 'Education')->value('id'), $centerB, false);
        $proposal = Proposal::factory()->create(['status' => ProposalStatus::Active, 'actual_date_begin' => '2026-01-01', 'actual_date_end' => '2026-12-31']);
        $template = ReportTemplate::factory()->confirmed()->forPlace($place, $proposal)->create();
        $report = MonthlyReport::factory()->validated()->create(['project_id' => null, 'report_template_id' => $template->id, 'period' => '2026-07-01']);
        MonthlyReportBeneficiary::factory()->create(['monthly_report_id' => $report->id, 'kind' => BeneficiaryKind::Completed, 'male' => 3, 'female' => 4, 'with_disability' => 1]);

        return $centerB;
    });
    $instance = mxxPage(['center' => 'c'.$centerB])->instance();

    expect($instance->matrix['rows'])->toBe([])
        ->and(invade($instance)->exportBeneficiaries()['rows'])->not->toBe([])
        ->and(invade($instance)->exportTable()['beneficiaries'])->toBeNull();
});

test('a PDF with the beneficiaries section renders', function () {
    $table = invade(mxxPage()->instance())->exportTable();

    expect($table['beneficiaries'])->not->toBeNull()
        ->and(MatrixPdfExport::render($table))->toStartWith('%PDF');
});

test('the table says where the figure columns start, and that is the target heading', function () {
    $table = invade(mxxPage()->instance())->exportTable();

    expect($table['headings'][$table['figureFrom']])->toBe(__('reports.matrix.target'));
});

test('the Excel file holds the filter block, the heading and the same rows as the CSV', function () {
    $query = ['city' => (string) $this->mxx['city']];
    $csv = downloadedCsv(mxxPage($query)->call('exportCsv'));
    $page = mxxPage($query)->call('exportExcel');
    $excel = mxxWorkbook($page);
    $headingIndex = collect($excel)->search(fn (array $row): bool => $row[0] === __('reports.matrix.code'));

    $page->assertFileDownloaded('monthly-matrix-2026-11-15.xlsx');

    expect(array_slice($excel[0], 0, 2))->toEqual([__('reports.matrix.city'), 'Aleppo'])
        ->and($headingIndex)->not->toBeFalse()
        ->and(array_slice($excel, $headingIndex + 1))->toHaveCount(1)
        ->and($excel[$headingIndex + 1])->toContain('Children enrolled')->toContain('Center One · Aleppo')
        ->and(array_slice($excel[$headingIndex + 1], 0, 7))->toBe(array_slice(collect($csv)->first(fn (array $row): bool => ($row[1] ?? null) === 'Children enrolled'), 0, 7))
        ->and($excel[$headingIndex + 1][7])->toBe(100)
        ->and(collect($csv)->first(fn (array $row): bool => ($row[1] ?? null) === 'Children enrolled')[7])->toBe('100')
        ->and(collect($excel[$headingIndex + 1])->contains(30))->toBeTrue();
});

test('a formula-looking cell is written as a string cell', function () {
    $table = ['name' => 'x', 'headings' => ['Name', 'Value'], 'rows' => [['=1+1', '12.5'], ['007', '-3']], 'preamble' => [['Proposal', '=HYPERLINK("x")']]];

    ob_start();
    MatrixExcelExport::download($table)->sendContent();
    $path = tempnam(sys_get_temp_dir(), 'mxf').'.xlsx';
    file_put_contents($path, ob_get_clean());

    $zip = new ZipArchive;
    $zip->open($path);
    $sheetXml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    unlink($path);

    expect($sheetXml)->not->toContain('<f>')->not->toContain('<f ')
        ->and($sheetXml)->toContain('=1+1')->toContain('=HYPERLINK')->toContain('007')
        ->and($sheetXml)->toContain('<t>12.5</t>');
});

test('the PDF is a PDF named like the CSV, and its HTML carries the rows', function () {
    $page = mxxPage()->call('exportPdf');

    $page->assertFileDownloaded('monthly-matrix-2026-11-15.pdf');

    expect(base64_decode((string) data_get($page->effects, 'download.content')))->toStartWith('%PDF');

    $html = MatrixPdfExport::html(invade(mxxPage()->instance())->exportTable());

    expect($html)->toContain('Children enrolled')->toContain('Center One · Aleppo')->toContain('Jul 2026')->toContain('dir="ltr"');
});

test('an Arabic page gives Arabic headings in both files and an RTL PDF', function () {
    $user = userWithRole('MEAL');
    $user->forceFill(['locale' => 'ar'])->save();
    app()->setLocale('ar');

    $page = Livewire::actingAs($user)->withQueryParams(['from' => '2026-07', 'to' => '2026-08'])->test('pages::reports.monthly-matrix');
    $excel = mxxWorkbook($page->call('exportExcel'));
    $html = MatrixPdfExport::html(invade($page->instance())->exportTable());
    $pdfPage = Livewire::actingAs($user)->withQueryParams(['from' => '2026-07', 'to' => '2026-08'])->test('pages::reports.monthly-matrix')->call('exportPdf');
    $pdf = base64_decode((string) data_get($pdfPage->effects, 'download.content'));

    expect($pdf)->toStartWith('%PDF')->and(strlen($pdf))->toBeGreaterThan(1000);
    expect(collect($excel)->contains(fn (array $row): bool => $row[0] === trans('reports.matrix.code', [], 'ar') && in_array('آب 2026', $row, true)))->toBeTrue()
        ->and($html)->toContain('dir="rtl"')->toContain('الأطفال المسجلون')->not->toContain('Children enrolled');
});

test('the Excel and PDF downloads share the ten a minute limit with the CSV', function () {
    $page = mxxPage();

    foreach (range(1, 4) as $unused) {
        $page->call('exportCsv');
    }

    foreach (range(1, 3) as $unused) {
        $page->call('exportExcel');
        $page->call('exportPdf');
    }

    $page->call('exportExcel')->assertNoFileDownloaded();
    $page->call('exportPdf')->assertNoFileDownloaded();
});

test('a numeric-looking center name stays text while the figure columns are numbers', function () {
    $headings = ['Code', 'Indicator', 'Center', 'City', 'Source', 'Measure', 'Breakdown', __('reports.matrix.target'), 'Jul 2026', 'Total'];
    $table = ['name' => 'x', 'figureFrom' => 7, 'headings' => $headings, 'rows' => [['1', 'Name', '12345', '99', '', 'Count', '', '100', '10', '10']], 'preamble' => []];

    ob_start();
    MatrixExcelExport::download($table)->sendContent();
    $path = tempnam(sys_get_temp_dir(), 'mxn').'.xlsx';
    file_put_contents($path, ob_get_clean());

    $reader = new Reader;
    $reader->open($path);
    $rows = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = $row->toArray();
        }
    }

    $reader->close();
    unlink($path);

    expect($rows[1][0])->toBe('1')->and($rows[1][2])->toBe('12345')->and($rows[1][3])->toBe('99')
        ->and($rows[1][7])->toBe(100)->and($rows[1][9])->toBe(10);
});

test('a PDF of several chunks of rows still renders', function () {
    $headings = array_map(fn (int $i): string => 'Column '.$i, range(1, 10));
    $rows = array_map(fn (int $i): array => array_map(fn (int $c): string => 'Row '.$i.' cell '.$c.' Children enrolled', range(1, 10)), range(1, 250));

    $pdf = MatrixPdfExport::render(['name' => 'big', 'headings' => $headings, 'rows' => $rows, 'preamble' => [['City', 'Aleppo']]]);

    expect($pdf)->toStartWith('%PDF');
});

test('a view with more rows than the PDF cap is refused with a toast and spends no export, while Excel stays open', function () {
    config(['reports.pdf_max_rows' => 0]);

    $user = userWithRole('MEAL');
    $page = Livewire::actingAs($user)->withQueryParams(['from' => '2026-07', 'to' => '2026-08'])->test('pages::reports.monthly-matrix')->call('exportPdf');

    $page->assertNoFileDownloaded()->assertDispatched('toast-show');
    expect(RateLimiter::attempts('monthly-matrix-export:'.$user->id))->toBe(0);

    mxxPage()->call('exportExcel')->assertFileDownloaded();
});

test('Arabic text with tashkeel, Arabic-Indic digits and brackets stays logical in the HTML and renders to a PDF', function () {
    app()->setLocale('ar');
    $label = 'مَرْكَز (الأَوَّل) ٢٠٢٦ [Center One]';
    $table = ['name' => 'sample', 'headings' => ['الرمز', 'المؤشر'], 'rows' => [['A-1', $label]], 'preamble' => [['المدينة', 'حلب']]];

    $pdf = MatrixPdfExport::render($table);
    // Kept (storage/app is gitignored) so a reviewer can open the Arabic PDF by eye.
    $path = storage_path('app/mpdf/sample-arabic.pdf');
    file_put_contents($path, $pdf);

    expect(MatrixPdfExport::html($table))->toContain(e($label))->toContain('dir="rtl"')
        ->and($pdf)->toStartWith('%PDF')
        ->and(strlen($pdf))->toBeGreaterThan(1000);
});

test('a user without the reports permission is refused both downloads', function () {
    Livewire::actingAs(User::factory()->create())->test('pages::reports.monthly-matrix')->call('exportExcel')->assertForbidden();
    Livewire::actingAs(User::factory()->create())->test('pages::reports.monthly-matrix')->call('exportPdf')->assertForbidden();
});
