<?php

declare(strict_types=1);

use App\Enums\IndicatorCollector;
use App\Enums\ReviewerSlot;
use App\Models\LibraryIndicator;
use App\Models\MonthlyReportLine;
use App\Models\PlanUpdate;
use App\Models\ProgramTemplate;
use App\Models\ProposalReviewer;
use App\Models\ReportTemplateLine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Project removal clean-up (2026-12-10): a center's responsible, its team and
| the rows of a beneficiaries change are stored under center names, and the
| migration that renames them runs both ways and twice.
*/

function renameCenterStoredValues(): Migration
{
    return require collect(glob(database_path('migrations/*_rename_center_stored_values.php')))->sole();
}

/**
 * The stored value of every renamed column, the collector default and the
 * key the beneficiaries change lists its rows under.
 *
 * @return array<string, mixed>
 */
function centerStoredValues(object $fixture): array
{
    $properties = json_decode((string) DB::table('activities')->where('id', $fixture->activity)->value('properties'), true);

    return [
        'slot' => DB::table('proposal_reviewers')->where('id', $fixture->reviewer)->value('slot'),
        'collected_by' => DB::table('library_indicators')->where('id', $fixture->library)->value('collected_by'),
        'meal' => DB::table('library_indicators')->where('id', $fixture->meal)->value('collected_by'),
        'program_template' => DB::table('library_indicator_program_template')->where('program_template_id', $fixture->programTemplate)->value('entered_by'),
        'template_line' => DB::table('report_template_lines')->where('id', $fixture->templateLine)->value('entered_by'),
        'report_line' => DB::table('monthly_report_lines')->where('id', $fixture->reportLine)->value('entered_by'),
        'returned_to' => DB::table('plan_updates')->where('id', $fixture->planUpdate)->value('returned_to'),
        'default' => trim((string) collect(Schema::getColumns('library_indicators'))->firstWhere('name', 'collected_by')['default'], "'"),
        'activity_keys' => collect($properties)->keys()->sort()->values()->all(),
        'activity_rows' => $properties['centers'] ?? $properties['projects'],
    ];
}

beforeEach(function () {
    $library = LibraryIndicator::factory()->create(['collected_by' => IndicatorCollector::CenterTeam]);
    $programTemplate = ProgramTemplate::factory()->create();
    $programTemplate->indicators()->attach($library->id, ['entered_by' => IndicatorCollector::CenterTeam->value]);

    $this->fixture = (object) [
        'library' => $library->id,
        'meal' => LibraryIndicator::factory()->create(['collected_by' => IndicatorCollector::Meal])->id,
        'programTemplate' => $programTemplate->id,
        'reviewer' => ProposalReviewer::factory()->create(['slot' => ReviewerSlot::CenterResponsible])->id,
        'templateLine' => ReportTemplateLine::factory()->create(['entered_by' => IndicatorCollector::CenterTeam])->id,
        'reportLine' => MonthlyReportLine::factory()->create(['entered_by' => IndicatorCollector::CenterTeam])->id,
        'planUpdate' => PlanUpdate::factory()->create(['returned_to' => 'center_responsible'])->id,
        'activity' => DB::table('activities')->insertGetId([
            'subject_type' => 'proposal', 'subject_id' => 1, 'module' => 'proposals', 'event' => 'proposal.beneficiaries_changed', 'changes' => '{}',
            'properties' => json_encode(['reason' => 'Donor widened it', 'centers' => [['location_id' => 7, 'name' => 'Idlib', 'from' => 400, 'to' => 650]]]),
            'created_at' => now(), 'updated_at' => now(),
        ]),
    ];
});

afterEach(fn () => renameCenterStoredValues()->up());

test('down puts the project names back and up renames them to center names, twice without harm', function () {
    $rows = [['location_id' => 7, 'name' => 'Idlib', 'from' => 400, 'to' => 650]];

    renameCenterStoredValues()->down();
    renameCenterStoredValues()->down();

    expect(centerStoredValues($this->fixture))->toEqual([
        'slot' => 'project_owner',
        'collected_by' => 'project_team',
        'meal' => 'meal',
        'program_template' => 'project_team',
        'template_line' => 'project_team',
        'report_line' => 'project_team',
        'returned_to' => 'project_manager',
        'default' => 'project_team',
        'activity_keys' => ['projects', 'reason'],
        'activity_rows' => $rows,
    ]);

    renameCenterStoredValues()->up();
    renameCenterStoredValues()->up();

    expect(centerStoredValues($this->fixture))->toEqual([
        'slot' => 'center_responsible',
        'collected_by' => 'center_team',
        'meal' => 'meal',
        'program_template' => 'center_team',
        'template_line' => 'center_team',
        'report_line' => 'center_team',
        'returned_to' => 'center_responsible',
        'default' => 'center_team',
        'activity_keys' => ['centers', 'reason'],
        'activity_rows' => $rows,
    ]);
});
