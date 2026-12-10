<?php

use App\Actions\MonthlyReports\ApproveMonthlyReportAsOfficer;
use App\Actions\MonthlyReports\ValidateMonthlyReport;
use App\Actions\Proposals\SaveProposal;
use App\Enums\AssignmentStatus;
use App\Enums\Currency;
use App\Enums\DonorAttribution;
use App\Enums\FileType;
use App\Enums\MonthlyReportStatus;
use App\Enums\ProposalStatus;
use App\Enums\ResultType;
use App\Models\Account;
use App\Models\Activity;
use App\Models\Assignment;
use App\Models\Donor;
use App\Models\DonorProposal;
use App\Models\FundingAgreementInstallment;
use App\Models\Indicator;
use App\Models\IndicatorProgress;
use App\Models\LibraryIndicator;
use App\Models\Media;
use App\Models\MonthlyReport;
use App\Models\MonthlyReportBeneficiary;
use App\Models\MonthlyReportFile;
use App\Models\MonthlyReportLine;
use App\Models\MonthlyReportLineShare;
use App\Models\Permission;
use App\Models\PlanIndicator;
use App\Models\Program;
use App\Models\Proposal;
use App\Models\ProposalChangeRequest;
use App\Models\ProposalLocation;
use App\Models\Report;
use App\Models\ReportTemplate;
use App\Models\Result;
use App\Models\Role;
use App\Models\Sector;
use App\Models\Strategy;
use App\Models\Task;
use App\Models\TaskAssignee;
use App\Models\TransfersTracking;
use App\Models\User;
use App\Models\UserNotification;
use App\Notifications\Alerts\NotificationSettings;
use App\Notifications\NotificationPresenter;
use App\Support\EmployeeProfile;
use App\Support\FileKeyring;
use App\Support\Reporting\BeneficiaryLayout;
use App\Support\Slots;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function (): void {
        createHrSchema();
        useFileKey(newFileKey());
    })
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * A fresh random file encryption key. No real key is ever committed: every
 * Feature test starts with one of these.
 */
function newFileKey(): string
{
    return 'base64:'.base64_encode(random_bytes(32));
}

/**
 * Point uploads at a file key (and decrypt-only previous keys) and drop the
 * memoized keyring so the next store or stream uses them. Mirrors useAppKey().
 *
 * @param  array<string, string>  $previousKeys  key id => key
 */
function useFileKey(?string $key, string $keyId = 'k1', array $previousKeys = []): void
{
    config([
        'files.encryption.key' => $key,
        'files.encryption.key_id' => $keyId,
        'files.encryption.previous_keys' => array_map(
            fn (string $id, string $previousKey): string => $id.':'.$previousKey,
            array_keys($previousKeys),
            array_values($previousKeys),
        ),
    ]);

    FileKeyring::forget();
}

/**
 * Insert a strategy and return its id.
 *
 * These helpers hand back ids rather than models on purpose: the tests around
 * them assert database-level behaviour (column defaults, foreign key actions,
 * unique indexes) and read their rows back through the query builder, so an
 * Eloquent cast must not sit between the assertion and the stored value.
 */
function insertStrategy(): int
{
    return Strategy::factory()->create([
        'name' => 'Country Strategy',
        'start_year' => 2021,
        'end_year' => 2025,
    ])->id;
}

/**
 * Insert a program under the given strategy and manager, and return its id.
 */
function insertProgram(int $strategyId, int $managerId, string $name = 'WASH'): int
{
    return Program::factory()->create([
        'name_en' => $name,
        'strategy_id' => $strategyId,
        'manager_id' => $managerId,
    ])->id;
}

/**
 * Insert a proposal with only its required columns, and return its id.
 *
 * `status` and the actual dates are left out so the column defaults decide
 * them. A proposal always has a donor: pass one to pair it with an agreement,
 * otherwise the factory creates one.
 */
function insertProposal(string $name = 'Emergency WASH Response', ?int $donorId = null): int
{
    return Proposal::factory()->create([
        'name' => $name,
        ...($donorId === null ? [] : ['donor_id' => $donorId]),
        'planned_date_begin' => '2026-01-01',
        'planned_date_end' => '2026-12-31',
    ])->id;
}

/**
 * Insert an HR city and return its id.
 *
 * Projects are delivered in HR cities, so this is a thin alias of insertHrCity()
 * kept for the many schema tests that build a project.
 */
function insertCity(?string $name = null): int
{
    return insertHrCity($name ?? 'Aleppo');
}

/**
 * Insert a donor and return its id.
 */
function insertDonor(string $name = 'UNICEF'): int
{
    return Donor::factory()->create(['name' => $name])->id;
}

/**
 * Insert a funding agreement between a donor and a proposal, and return its id.
 *
 * Leaving $currency null exercises the column default rather than setting it.
 */
function insertDonorProposal(int $donorId, int $proposalId, string $budget = '500000.00', ?Currency $currency = null, ?string $externalProjectNumber = null): int
{
    $agreement = [
        'donor_id' => $donorId,
        'proposal_id' => $proposalId,
        'budget' => $budget,
    ];

    if ($currency !== null) {
        $agreement['currency'] = $currency;
    }

    if ($externalProjectNumber !== null) {
        $agreement['external_project_number'] = $externalProjectNumber;
    }

    // An agreement's donor is its proposal's: point a still-unfunded proposal
    // at the donor funding it, so a second agreement fails at the constraint.
    $hasAgreement = DB::table('donor_proposal')->where('proposal_id', $proposalId)->exists();

    if (! $hasAgreement) {
        DB::table('proposals')->where('id', $proposalId)->update(['donor_id' => $donorId]);
    }

    return DonorProposal::factory()->create($agreement)->id;
}

/**
 * Insert a task against a proposal.
 *
 * `source_type`/`source_id` are polymorphic and carry no foreign key. This
 * wrapper keeps the proposal-shaped call sites that predate the morph working
 * unchanged; use Task::factory()->create(['source_type' =>
 * ..., 'source_id' => ...]) directly for the other source types.
 */
function insertTask(int $proposalId, int $assignedTo, int $createdBy, string $title = 'Draft the distribution plan'): int
{
    $taskId = Task::factory()->create([
        'source_type' => 'proposal',
        'source_id' => $proposalId,
        'title' => $title,
        'description' => null,
        'created_by' => $createdBy,
    ])->id;

    TaskAssignee::factory()->create([
        'task_id' => $taskId,
        'employee_id' => $assignedTo,
    ]);

    return $taskId;
}

/**
 * Insert a logframe result, optionally nested under a parent result and
 * optionally attached to a program.
 */
function insertResult(?int $parentId = null, ?int $programId = null, ResultType $type = ResultType::Outcome, string $statement = 'Improved access to safe drinking water.'): int
{
    return Result::factory()->create([
        'statement' => $statement,
        'parent_id' => $parentId,
        'program_id' => $programId,
        'type' => $type,
    ])->id;
}

/**
 * Insert an indicator under the given result, and return its id.
 */
function insertIndicator(int $resultId, string $name = 'Number of people reached'): int
{
    return Indicator::factory()->create([
        'name' => $name,
        'result_id' => $resultId,
    ])->id;
}

/**
 * Insert a planned target for an indicator, and return its id.
 *
 * `source_type`/`source_id` are polymorphic and carry no foreign key, so the
 * caller decides what the target is planned against.
 */
function insertPlanIndicator(int $indicatorId, string $sourceType, int $sourceId, ?int $locationId = null, string $target = '12000.00'): int
{
    return PlanIndicator::factory()->create([
        'source_type' => $sourceType,
        'source_id' => $sourceId,
        'indicator_id' => $indicatorId,
        'target' => $target,
        'proposal_location_id' => $locationId,
    ])->id;
}

/**
 * Insert a reported actual against a planned target, and return its id.
 */
function insertReport(int $planIndicatorId, int $userId, string $value = '9500.00'): int
{
    return Report::factory()->create([
        'plan_indicator_id' => $planIndicatorId,
        'user_id' => $userId,
        'planned_date' => '2026-03-31',
        'value' => $value,
        'narrative_report_notes' => null,
    ])->id;
}

/**
 * Insert an organisational bank account, and return its id.
 */
function insertAccount(string $name = 'Operations USD'): int
{
    return Account::factory()->create([
        'account_name' => $name,
        'opened_at' => '2024-03-15',
    ])->id;
}

/**
 * Insert a file against a project, and return its id.
 *
 * `collection`, `disk` and `uploaded_at` are omitted so the column defaults
 * stay under test. `mediableType` takes the morph map KEY, matching what the
 * column stores.
 */
function insertMedia(string $mediableType, int $mediableId, int $uploadedBy): int
{
    return Media::factory()->create([
        'mediable_type' => $mediableType,
        'mediable_id' => $mediableId,
        'uploaded_by' => $uploadedBy,
        'path' => 'media/fixture.pdf',
        'original_name' => 'fixture.pdf',
        'type' => FileType::Pdf,
        'mime_type' => null,
        'size' => null,
    ])->id;
}

/**
 * Insert a dated reading against an indicator, and return its id.
 */
function insertIndicatorProgress(int $indicatorId, int $recordedBy, string $date = '2026-03-31', string $value = '4200.00'): int
{
    return IndicatorProgress::factory()->create([
        'indicator_id' => $indicatorId,
        'date' => $date,
        'value' => $value,
        'notes' => null,
        'source_of_verification' => null,
        'recorded_by' => $recordedBy,
    ])->id;
}

/**
 * Build the slice of the HR schema hc-tracking reads, on the `hr` test connection.
 *
 * phpunit.xml points `hr` at an in-memory SQLite database, so tests never touch
 * the real hr_db. Columns mirror the hchr_ tables for what the app reads.
 */
function createHrSchema(): void
{
    $schema = Schema::connection('hr');

    $schema->create('cities', function (Blueprint $table): void {
        $table->id();
        $table->string('name_en');
        $table->string('name_ar');
        $table->string('slug')->unique();
        $table->string('code')->unique();
        $table->boolean('is_active')->default(true);
        $table->timestamps();
    });

    $schema->create('programs', function (Blueprint $table): void {
        $table->id();
        $table->text('name');
        $table->text('description_en')->nullable();
        $table->text('description_ar')->nullable();
        $table->string('code');
        $table->string('slug')->unique();
        $table->dateTime('start_date')->nullable();
        $table->dateTime('end_date')->nullable();
        $table->boolean('is_active')->default(true);
        $table->timestamps();
    });

    $schema->create('departments', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('code');
        $table->text('description_en')->nullable();
        $table->text('description_ar')->nullable();
        $table->string('email')->nullable();
        $table->timestamps();
    });

    $schema->create('employees', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('city_id')->nullable();
        $table->string('first_name_en');
        $table->string('first_name_ar');
        $table->string('last_name_en');
        $table->string('last_name_ar');
        $table->string('username')->unique();
        $table->boolean('is_active')->default(true);
        $table->boolean('is_board_member')->default(false);
        $table->timestamps();
    });

    $schema->create('users', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('employee_id')->nullable();
        $table->string('email')->unique();
        $table->timestamp('email_verified_at')->nullable();
        $table->string('password');
        $table->rememberToken();
        $table->timestamps();
    });

    $schema->create('centers', function (Blueprint $table): void {
        $table->id();
        $table->string('name_en');
        $table->string('name_ar');
        $table->unsignedBigInteger('city_id');
        $table->boolean('is_active')->default(true);
        $table->timestamps();
    });

    $schema->create('job_levels', function (Blueprint $table): void {
        $table->id();
        $table->string('name_en');
        $table->string('name_ar');
        $table->integer('grade')->nullable();
        $table->timestamps();
    });

    $schema->create('positions', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('department_id');
        $table->unsignedBigInteger('program_id')->nullable();
        $table->unsignedBigInteger('center_id')->nullable();
        $table->unsignedBigInteger('city_id')->nullable();
        $table->unsignedBigInteger('job_level_id')->nullable();
        $table->unsignedBigInteger('direct_manager_id')->nullable();
        $table->unsignedBigInteger('tech_manager_id')->nullable();
        $table->string('title_en');
        $table->string('title_ar');
        $table->boolean('is_active')->default(true);
        $table->timestamps();
    });

    $schema->create('contracts', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('employee_id');
        $table->unsignedBigInteger('position_id');
        $table->dateTime('start_date')->nullable();
        $table->text('salary')->nullable();
        $table->unsignedTinyInteger('currency')->nullable();
        $table->boolean('is_active')->default(true);
        $table->timestamps();
    });

    $schema->create('media', function (Blueprint $table): void {
        $table->id();
        $table->string('model_type');
        $table->unsignedBigInteger('model_id');
        $table->string('collection_name');
        $table->string('file_name');
        $table->string('mime_type')->nullable();
        $table->string('disk');
        $table->timestamps();
    });

    $schema->create('holidays', function (Blueprint $table): void {
        $table->id();
        $table->string('name')->nullable();
        $table->date('start_date');
        $table->date('end_date');
        $table->string('holidayable_type');
        $table->unsignedBigInteger('holidayable_id');
        $table->boolean('is_recurring')->default(false);
        $table->timestamps();
    });
}

/**
 * Insert an HR holiday attached to one HR record (a center, city or program)
 * and return its id.
 */
function insertHrHoliday(string $holidayableType, int $holidayableId, string $startDate, ?string $endDate = null, bool $isRecurring = false): int
{
    return DB::connection('hr')->table('holidays')->insertGetId([
        'start_date' => $startDate,
        'end_date' => $endDate ?? $startDate,
        'holidayable_type' => $holidayableType,
        'holidayable_id' => $holidayableId,
        'is_recurring' => $isRecurring,
    ]);
}

/**
 * Insert an HR city and return its id.
 *
 * HR models are read-only, so HR fixtures go through the query builder on the
 * `hr` test connection instead of a factory.
 */
function insertHrCity(string $nameEn = 'Aleppo', string $nameAr = 'حلب', bool $isActive = true): int
{
    return DB::connection('hr')->table('cities')->insertGetId([
        'name_en' => $nameEn,
        'name_ar' => $nameAr,
        'slug' => fake()->unique()->slug(),
        'code' => fake()->unique()->bothify('??####'),
        'is_active' => $isActive,
    ]);
}

/**
 * Fill the empty test HR database with the programs and cities the real-data
 * seeders point at by id (programs 1-14, cities 1-17), with the first four programs
 * managed by an HR Program Manager, so a full database
 * seed has the HR records production already has.
 */
function insertHrSeedReferenceData(): void
{
    foreach (range(1, 14) as $id) {
        DB::connection('hr')->table('programs')->insert([
            'id' => $id,
            'name' => 'Program '.$id,
            'code' => 'P'.$id,
            'slug' => 'program-'.$id,
            'is_active' => true,
        ]);
    }

    foreach (range(1, 17) as $i) {
        insertHrCity('City '.$i);
    }

    $department = insertHrDepartment();

    foreach (range(1, 4) as $programId) {
        insertHrContract(insertHrEmployee(), insertHrPosition($department, 'Program Manager', $programId));
    }
}

/**
 * Insert an HR program and return its id.
 */
function insertHrProgram(string $name = 'Hope Center', bool $isActive = true, ?string $code = null): int
{
    return DB::connection('hr')->table('programs')->insertGetId([
        'name' => $name,
        'code' => $code ?? fake()->bothify('??####'),
        'slug' => fake()->unique()->slug(),
        'is_active' => $isActive,
    ]);
}

/**
 * Insert an HR department and return its id.
 */
function insertHrDepartment(string $name = 'Water, Sanitation & Hygiene'): int
{
    return DB::connection('hr')->table('departments')->insertGetId([
        'name' => $name,
        'code' => fake()->unique()->bothify('??####'),
    ]);
}

/**
 * The `sectorIds` a new project's form needs (D-47: at least one sector),
 * as the picker's checkboxes send them: one fresh active sector.
 *
 * @return list<string>
 */
function newProjectSectorIds(): array
{
    return [(string) Sector::factory()->create()->id];
}

/**
 * Insert an HR center (a building in a city) and return its id.
 */
function insertHrCenter(int $cityId, string $nameEn = 'Hope Center Aleppo', string $nameAr = 'مركز الأمل حلب', bool $isActive = true): int
{
    return DB::connection('hr')->table('centers')->insertGetId([
        'name_en' => $nameEn,
        'name_ar' => $nameAr,
        'city_id' => $cityId,
        'is_active' => $isActive,
    ]);
}

/**
 * Insert an HR job level and return its id.
 */
function insertHrJobLevel(string $nameEn = 'Senior', string $nameAr = 'أول', ?int $grade = 3): int
{
    return DB::connection('hr')->table('job_levels')->insertGetId([
        'name_en' => $nameEn,
        'name_ar' => $nameAr,
        'grade' => $grade,
    ]);
}

/**
 * Insert an HR employee and return its id.
 */
function insertHrEmployee(?int $cityId = null, string $firstNameEn = 'Sami', string $lastNameEn = 'Haddad', string $firstNameAr = 'سامي', string $lastNameAr = 'حداد', bool $isActive = true): int
{
    return DB::connection('hr')->table('employees')->insertGetId([
        'city_id' => $cityId,
        'first_name_en' => $firstNameEn,
        'first_name_ar' => $firstNameAr,
        'last_name_en' => $lastNameEn,
        'last_name_ar' => $lastNameAr,
        'username' => fake()->unique()->userName(),
        'is_active' => $isActive,
    ]);
}

/**
 * Insert an HR employee photo row (Spatie media, avatar collection) and return its id.
 */
function insertHrAvatar(int $employeeId, string $fileName = 'photo.png', string $disk = 'public', string $mimeType = 'image/png'): int
{
    return DB::connection('hr')->table('media')->insertGetId([
        'model_type' => 'App\Models\Employee',
        'model_id' => $employeeId,
        'collection_name' => 'avatar',
        'file_name' => $fileName,
        'mime_type' => $mimeType,
        'disk' => $disk,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * Insert an HR login account and return its id.
 */
function insertHrUser(?int $employeeId, string $email, string $password = 'password'): int
{
    return DB::connection('hr')->table('users')->insertGetId([
        'employee_id' => $employeeId,
        'email' => $email,
        'password' => bcrypt($password),
    ]);
}

/**
 * Insert an HR position (within a department) and return its id.
 */
function insertHrPosition(int $departmentId, string $titleEn = 'Officer', ?int $programId = null, bool $isActive = true, ?int $directManagerId = null, ?int $centerId = null, ?int $cityId = null, ?int $jobLevelId = null): int
{
    return DB::connection('hr')->table('positions')->insertGetId([
        'department_id' => $departmentId,
        'program_id' => $programId,
        'center_id' => $centerId,
        'city_id' => $cityId,
        'job_level_id' => $jobLevelId,
        'direct_manager_id' => $directManagerId,
        'title_en' => $titleEn,
        'title_ar' => $titleEn,
        'is_active' => $isActive,
    ]);
}

/**
 * Insert an HR contract linking an employee to a position, and return its id.
 */
function insertHrContract(int $employeeId, int $positionId, bool $isActive = true, ?string $startDate = null): int
{
    return DB::connection('hr')->table('contracts')->insertGetId([
        'employee_id' => $employeeId,
        'position_id' => $positionId,
        'start_date' => $startDate ?? now()->toDateTimeString(),
        'is_active' => $isActive,
    ]);
}

/**
 * An HR employee who is a department manager under D-65: an active contract on
 * a position carrying the configured manager job level. Returns the employee
 * id, so pages and panels gated on User::canSeeDepartmentTasks() (W-14) open
 * with userWithRole($role, insertHrDepartmentManager()).
 *
 * Pass $jobLevel to make the holder something else, or to store the level name
 * the way HR might (a different dash, odd spacing).
 */
function insertHrDepartmentManager(?int $departmentId = null, ?string $jobLevel = null): int
{
    $jobLevel ??= (string) config('access-control.department_manager_job_level');
    $employeeId = insertHrEmployee();

    insertHrContract($employeeId, insertHrPosition(
        $departmentId ?? insertHrDepartment(),
        jobLevelId: insertHrJobLevel($jobLevel, $jobLevel, 5),
    ));

    return $employeeId;
}

/**
 * A user holding one role, optionally linked to an HR employee. Seeds the
 * access-control catalog first when it is missing.
 *
 * Unlike the insertX() helpers this returns a model: the notification tests
 * assert behaviour (who hears about what), not stored column values. Created
 * with recording off: a fixture account is not news.
 */
function userWithRole(string $role, ?int $employeeId = null): User
{
    if (! Permission::query()->exists()) {
        test()->seed(RolesAndPermissionsSeeder::class);
    }

    return Activity::withoutRecording(fn (): User => User::factory()->role($role)->create(['employee_id' => $employeeId]));
}

/**
 * One location row for the proposal form's `locations.0`: a fresh HR city, a
 * program with a manager and a city-wide (field work, no center) row, so a
 * form test that only needs "a place" fills it in one `set`.
 *
 * @return array<string, mixed>
 */
function proposalPlaceRow(): array
{
    $cityId = insertHrCity('Place '.Str::random(5), 'مكان');
    $employeeId = insertHrEmployee($cityId);

    return [
        'key' => Str::random(8),
        'city_id' => (string) $cityId,
        'program_id' => (string) Program::factory()->create(['manager_id' => $employeeId])->id,
        'responsible_employee_id' => (string) $employeeId,
        'center_ids' => [],
        'city_wide' => true,
        'is_new' => false,
    ];
}

/**
 * A complete place of the proposal whose responsible has acknowledged being
 * in charge — what `ApproveProposal` needs to approve (Y-17).
 *
 * @param  array<string, mixed>  $attributes  passed to ProposalLocation::factory()
 */
function approvablePlace(Proposal $proposal, array $attributes = []): ProposalLocation
{
    $cityId = insertHrCity('Place '.Str::random(5), 'مكان');
    $employeeId = insertHrEmployee($cityId);

    $row = ProposalLocation::factory()->create([
        'proposal_id' => $proposal->id,
        'city_id' => $cityId,
        'program_id' => Program::factory()->create(['manager_id' => $employeeId])->id,
        'responsible_employee_id' => $employeeId,
        'target_beneficiaries' => 10,
        ...$attributes,
    ]);
    $row->centers()->create(['center_id' => insertHrCenter($cityId, 'C'.Str::random(6))]);
    $row->currentAssignment('responsible_employee_id')?->forceFill([
        'status' => AssignmentStatus::Acknowledged->value,
        'responded_at' => now(),
    ])->save();

    return $row->fresh();
}

/**
 * One complete location-row payload for `SaveProposal`'s `locations` key: a
 * fresh HR city, a program, a responsible who manages it, and a center of
 * that city.
 *
 * Y-17: a proposal is created with its places and links no project, so every
 * fixture that creates one through SaveProposal sends at least one of these.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function placePayload(array $overrides = []): array
{
    $cityId = insertHrCity('Place '.Str::random(5), 'مكان');
    $employeeId = insertHrEmployee($cityId);

    return [
        'city_id' => $cityId,
        'program_id' => Program::factory()->create(['manager_id' => $employeeId])->id,
        'responsible_employee_id' => $employeeId,
        'center_ids' => [insertHrCenter($cityId, 'C'.Str::random(6))],
        ...$overrides,
    ];
}

/**
 * A monthly report at a location row's place (Y-16).
 *
 * A report belongs to a template, and a template reaches a row by matching
 * its place, so a test that wants "this row's report" needs a template at
 * that place: the one already there, or one of the Y-02 kind carried by the
 * row's own proposal.
 *
 * @param  array<string, mixed>  $attributes  passed to MonthlyReport::factory()
 */
function reportAtRow(ProposalLocation $row, array $attributes = []): MonthlyReport
{
    return Activity::withoutRecording(fn (): MonthlyReport => MonthlyReport::factory()->create([
        'report_template_id' => templateAtRow($row)->id,
        ...$attributes,
    ]));
}

/**
 * The report template at a row's place, carried by the row's proposal,
 * created on first ask.
 */
function templateAtRow(ProposalLocation $row): ReportTemplate
{
    return Activity::withoutRecording(function () use ($row): ReportTemplate {
        $template = ReportTemplate::query()->atPlace($row->place())->orderBy('id')->first();

        if ($template === null) {
            return ReportTemplate::factory()->forPlace($row->place(), $row->proposal)->create();
        }

        if (! $template->proposals()->whereKey($row->proposal_id)->exists()) {
            $template->proposals()->attach($row->proposal_id, ['joined_at' => now()]);
        }

        return $template;
    });
}

/**
 * The templates at a row's place (Y-18: a template reaches a row by place).
 *
 * @return Builder<ReportTemplate>
 */
function templatesOfRow(ProposalLocation $row): Builder
{
    return ReportTemplate::query()->atPlace($row->place());
}

/**
 * The monthly reports of the templates at a row's place.
 *
 * @return Builder<MonthlyReport>
 */
function reportsOfRow(ProposalLocation $row): Builder
{
    return MonthlyReport::query()->whereIn('report_template_id', templatesOfRow($row)->select('id'));
}

/**
 * One place of its own proposal, with no project behind it (Y-18).
 *
 * What a fixture needs when
 * it wants "a place on the Projects screen" and nothing about a project. The
 * row is complete — a program and a responsible employee — and delivers at one
 * HR center of its city, unless `city_wide` is passed, because a row is either
 * tied to centers or field work (D-88).
 *
 * The proposal is running unless one is given: a place exists only once a
 * proposal was approved (D-84, D-87). Pass the row's columns through
 * `$attributes` (the five targets, joined_on, stopped_on). An old `status`
 * key ('approved', 'active', 'closed', 'archived') picks the matching factory
 * state; old `start_date` / `end_date` become the new proposal's planned
 * dates, and `description` is ignored (spec 2026-12-09: a center has no
 * lifecycle, dates or description of its own).
 *
 * @param  array<string, mixed>  $attributes  passed to ProposalLocation::factory()
 */
function placeRow(array $attributes = []): ProposalLocation
{
    return Activity::withoutRecording(function () use ($attributes): ProposalLocation {
        $state = placeStateOf($attributes['status'] ?? null);
        $dates = array_filter([
            'planned_date_begin' => isset($attributes['start_date']) ? (string) $attributes['start_date'] : null,
            'planned_date_end' => isset($attributes['end_date']) ? (string) $attributes['end_date'] : null,
        ]);
        unset($attributes['status'], $attributes['start_date'], $attributes['end_date'], $attributes['description']);
        $attributes['proposal_id'] ??= Proposal::factory()->running()->create($dates + ($state === null ? [] : ['planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-12-31']))->id;

        $factory = ProposalLocation::factory()->complete();

        if (($attributes['city_wide'] ?? false) === false) {
            $factory = $factory->withCenters();
        }

        if ($state !== null) {
            $factory = $factory->{$state}();
        }

        return $factory->create($attributes)->fresh();
    });
}

/**
 * A place for a fixture that used to describe a project (Y-18): the old
 * project attributes in, one row of its own proposal out, with no project
 * behind it. `user_id` becomes the responsible employee, `center_id` the
 * row's one center (`center_id => null` leaves the center not set, D-82;
 * `city_wide => true` is field work, D-88), `name` the proposal's name, the
 * dates the proposal's planned period; the targets are the row's own. An old
 * `status` key picks the state when `$state` is not given; `description` is
 * ignored (spec 2026-12-09).
 *
 * @param  'draft'|'approved'|'active'|'stopped'|'closed'|'archived'|null  $state  the factory state of the row
 * @param  array<string, mixed>  $project
 */
function placeRowFrom(array $project = [], ?string $state = null, ?Proposal $proposal = null): ProposalLocation
{
    return Activity::withoutRecording(function () use ($project, $state, $proposal): ProposalLocation {
        $attributes = [];

        $state ??= placeStateOf($project['status'] ?? null);

        foreach (['program_id', 'city_id', 'schedule_weekend', 'working_days', 'joined_on', 'stopped_on', 'stopped_reason',
            'target_beneficiaries', 'target_men', 'target_women', 'target_boys', 'target_girls'] as $key) {
            if (array_key_exists($key, $project)) {
                $attributes[$key] = $project[$key] instanceof BackedEnum ? $project[$key]->value : $project[$key];
            }
        }

        if (array_key_exists('user_id', $project)) {
            $attributes['responsible_employee_id'] = $project['user_id'];
        }

        $proposalAttributes = array_filter([
            'name' => $project['name'] ?? null,
            'planned_date_begin' => isset($project['start_date']) ? (string) $project['start_date'] : ($state === null || $state === 'draft' ? null : '2026-01-01'),
            'planned_date_end' => isset($project['end_date']) ? (string) $project['end_date'] : ($state === null || $state === 'draft' ? null : '2026-12-31'),
        ]);
        $attributes['proposal_id'] = ($proposal ?? Proposal::factory()->running()->create($proposalAttributes))->id;

        $centerId = $project['center_id'] ?? null;
        $cityWide = (bool) ($project['city_wide'] ?? false);
        $centerNotSet = array_key_exists('center_id', $project) && $centerId === null;
        $factory = ProposalLocation::factory()->complete();

        if ($state !== null && $state !== 'draft') {
            $factory = $factory->{$state}();
        }

        $row = $factory->create($attributes + ['city_wide' => $cityWide]);

        if ($centerId !== null) {
            $row->centers()->create(['center_id' => $centerId]);
        } elseif (! $cityWide && ! $centerNotSet) {
            $row->centers()->create(['center_id' => insertHrCenter((int) $row->city_id, 'Center '.Str::random(6))]);
        }

        if ($row->stopped_on !== null && $row->centers()->exists()) {
            $row->centers()->update(['stopped_on' => $row->stopped_on->toDateString(), 'stopped_reason' => $row->stopped_reason]);
            $row->forceFill(['stopped_on' => null, 'stopped_reason' => null])->save();
        }

        return $row->fresh();
    });
}

/**
 * The four project-removal migrations of 2026-12-09, newest first. Tests that
 * replay migrations written before them (Y-18) rewind these first, so the
 * old migrations meet the schema they were written for, and replay them
 * after.
 *
 * @return list<Migration>
 */
function centerRemovalMigrations(): array
{
    return array_map(
        fn (string $name): Migration => require collect(glob(database_path('migrations/2026_12_09_*_'.$name.'.php')))->sole(),
        ['rename_project_activity_statuses_table', 'drop_lifecycle_columns_from_proposal_locations', 'create_location_redirects_table', 'add_center_dates_to_proposal_locations'],
    );
}

/**
 * Put the schema back to before the 2026-12-09 project removal.
 */
function rewindCenterRemoval(): void
{
    foreach (centerRemovalMigrations() as $migration) {
        $migration->down();
    }
}

/**
 * Apply the 2026-12-09 project removal again, oldest first.
 */
function replayCenterRemoval(): void
{
    foreach (array_reverse(centerRemovalMigrations()) as $migration) {
        $migration->up();
    }
}

/**
 * The ProposalLocationFactory state an old row `status` stood for, or null
 * for none or a draft (spec 2026-12-09: the column is gone; the states map
 * onto the facts that replaced it).
 */
function placeStateOf(mixed $status): ?string
{
    $value = $status instanceof BackedEnum ? $status->value : $status;

    return match ($value) {
        'approved', 'submitted' => 'approved',
        'active' => 'active',
        'closed', 'archived', 'stopped' => 'stopped',
        default => null,
    };
}

/**
 * A complete Indicator Library form submission for SaveLibraryIndicator: an
 * institutional (HC), monthly, numeric entry at OP1 unless overridden.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function libraryIndicatorInput(array $overrides = []): array
{
    return [
        'institutional' => true,
        'program_id' => null,
        'level_ref' => 'OP1',
        'name_ar' => 'عدد الأسر المستفيدة',
        'name_en' => 'Number of households reached',
        'definition' => null,
        'calculation_method' => null,
        'measure' => 'numeric',
        'unit' => 'households',
        'numerator_label' => null,
        'denominator_label' => null,
        'denominator_basis' => null,
        'is_disaggregated' => false,
        'collected_by' => 'project_team',
        'is_cumulative' => false,
        'frequency' => 'monthly',
        'frequency_note' => null,
        'follow_up_months' => null,
        'suggested_level' => null,
        'data_source' => null,
        'means_of_verification' => null,
        ...$overrides,
    ];
}

/**
 * Point the MEAL Manager slot (contracts §9) at a position held by the given
 * employee, or a new one, and return the holder's employee id.
 */
function holdMealManagerSlot(?int $employeeId = null): int
{
    $employeeId ??= insertHrEmployee(firstNameEn: 'Maha', lastNameEn: 'Manager');
    $positionId = insertHrPosition(insertHrDepartment('Monitoring & Evaluation'), 'MEAL Manager');
    insertHrContract($employeeId, $positionId);

    app(NotificationSettings::class)->save(['proposal_default_reviewers' => [
        'meal_manager' => $positionId, 'finance_manager' => null, 'fundraising_manager' => null, 'ceo' => null,
    ]]);

    // The holder is read through a remembered HR lookup; drop it so a slot moved mid-test is seen.
    EmployeeProfile::forgetRememberedLookup();

    return $employeeId;
}

/**
 * Put one HR employee on each change-request review slot's position (Y-09);
 * false leaves that slot vacant.
 *
 * @return array{finance: int|null, meal: int|null}
 */
function holdChangeReviewSlots(bool $finance = true, bool $meal = true): array
{
    $holders = ['finance' => null, 'meal' => null];
    $positions = ['finance' => null, 'meal' => null];

    if ($finance) {
        $holders['finance'] = insertHrEmployee(firstNameEn: 'Fadi', lastNameEn: 'Finance');
        $positions['finance'] = insertHrPosition(insertHrDepartment('Finance'), 'Finance Manager');
        insertHrContract($holders['finance'], $positions['finance']);
    }

    if ($meal) {
        $holders['meal'] = insertHrEmployee(firstNameEn: 'Maha', lastNameEn: 'Manager');
        $positions['meal'] = insertHrPosition(insertHrDepartment('Monitoring & Evaluation'), 'MEAL Manager');
        insertHrContract($holders['meal'], $positions['meal']);
    }

    app(NotificationSettings::class)->save(['proposal_default_reviewers' => [
        'meal_manager' => $positions['meal'], 'finance_manager' => $positions['finance'], 'fundraising_manager' => null, 'ceo' => null,
    ]]);

    EmployeeProfile::forgetRememberedLookup();

    return $holders;
}

/**
 * A pending change request on the proposal (Y-09), stored the way
 * RequestProposalChange stores it: `changes` is what SaveProposal computes
 * for the payload now, with both reviews waiting. Written without recording.
 *
 * @param  array<string, mixed>  $payload
 */
function pendingChangeRequestOn(Proposal $proposal, array $payload, ?User $requester = null, string $reason = 'The donor asked for this change.'): ProposalChangeRequest
{
    $requester ??= userWithRole('Public Relations');

    return Activity::withoutRecording(function () use ($proposal, $payload, $requester, $reason): ProposalChangeRequest {
        $changes = DB::transaction(fn (): array => app(SaveProposal::class)->changesFor($proposal->fresh(), $payload, $requester));

        return ProposalChangeRequest::factory()->withReviews()->create([
            'proposal_id' => $proposal->id,
            'requested_by' => $requester->id,
            'reason' => $reason,
            'changes' => $changes,
            'payload' => $payload,
        ]);
    });
}

/**
 * A MEAL user who holds the MEAL Manager slot: the one person who may assign
 * MEAL officers (contracts §12.3).
 */
function mealManager(): User
{
    $employeeId = insertHrEmployee(firstNameEn: 'Maha', lastNameEn: 'Manager');
    holdMealManagerSlot($employeeId);

    return userWithRole('MEAL', $employeeId);
}

/**
 * A fixture role for the "hide money, keep names" tests. It holds Public
 * Relations Manager's baseline without the funding agreement permissions
 * that role gained in T02 (D-31b), so no built-in role fits any more: it sees
 * donors and proposals but no agreement, budget or transfer. Pass the name to
 * userWithRole().
 */
function fundraiserWithoutAgreements(): string
{
    if (! Permission::query()->exists()) {
        test()->seed(RolesAndPermissionsSeeder::class);
    }

    Role::findOrCreate('Fundraiser', 'web')->syncPermissions(array_values(array_diff(
        config('access-control.role_baselines.Public Relations Manager'),
        ['funding-agreements.view', 'funding-agreements.create', 'funding-agreements.update'],
    )));

    return 'Fundraiser';
}

/**
 * The author of a report, holding a role that writes reports: the one person
 * who may change, submit or file evidence on the draft (see ReportPolicy).
 */
function reportAuthor(Report $report): User
{
    $author = User::query()->findOrFail($report->user_id);

    if (! $author->hasRole('Media Team')) {
        $author->assignRole('Media Team');
    }

    return $author;
}

/**
 * Every notification a user received, oldest first, as English sentences.
 *
 * @return list<string>
 */
function sentencesFor(User $user): array
{
    $presenter = app(NotificationPresenter::class);

    return UserNotification::query()->forUser($user)->orderBy('created_at')->get()
        ->map(fn (UserNotification $notification): string => $presenter->sentence($notification->data, 'en'))
        ->all();
}

/**
 * A genuine, harmless upload of the given type, padded to roughly $kilobytes.
 *
 * The SecureUpload rule inspects real content, so a zero-filled
 * UploadedFile::fake()->create() no longer passes for a PDF, image or Office file.
 */
function validUpload(string $name, int $kilobytes = 10): UploadedFile
{
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $padding = str_repeat('0', max(0, $kilobytes * 1024));

    $head = match ($extension) {
        'pdf' => "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n%",
        'png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='),
        'jpg', 'jpeg' => base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA='),
        default => null,
    };

    $content = match ($extension) {
        'pdf', 'png', 'jpg', 'jpeg' => $head.str_repeat('0', max(0, $kilobytes * 1024 - strlen($head))),
        default => (function () use ($extension, $padding): string {
            $path = tempnam(sys_get_temp_dir(), 'zip');
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);
            $zip->addFromString('[Content_Types].xml', '<Types/>');
            $zip->addFromString($extension === 'docx' ? 'word/document.xml' : 'xl/workbook.xml', '<x/>');
            $zip->addFromString('padding.txt', $padding);
            $zip->close();
            $bytes = (string) file_get_contents($path);
            unlink($path);

            return $bytes;
        })(),
    };

    return UploadedFile::fake()->createWithContent($name, $content);
}

/**
 * The rows of the CSV file a Livewire action just sent, heading row first.
 *
 * @return list<list<string>>
 */
function downloadedCsv(Testable $component): array
{
    $content = (string) base64_decode((string) data_get($component->effects, 'download.content'));
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $content));
    rewind($stream);

    $rows = [];
    while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
        $rows[] = $row;
    }

    fclose($stream);

    return $rows;
}

/**
 * An overdue task at a fresh place (Y-18: a location row), assigned to one
 * person, written without recording.
 */
function overdueTaskFor(User $assignee, string $due, ?int $programId = null): Task
{
    return Activity::withoutRecording(function () use ($assignee, $due, $programId): Task {
        $row = placeRowFrom(['start_date' => '2026-01-01', 'end_date' => '2027-12-31', ...($programId === null ? [] : ['program_id' => $programId])], 'active');
        $task = Task::factory()->create(['due_date' => $due, 'title' => 'Plan', 'source_type' => 'proposal_location', 'source_id' => $row->id]);
        $task->taskAssignees()->delete();
        $task->taskAssignees()->create(['employee_id' => $assignee->employee_id]);

        return $task;
    });
}

/**
 * Travel to $at and run one alert scanner; returns how many notifications it sent.
 */
function runScanner(string $class, string $at): int
{
    test()->travelTo(CarbonImmutable::parse($at));

    return app($class)->scan(CarbonImmutable::now());
}

/*
| Donor report fixtures (T19): an approved proposal, its centers, targets and
| validated monthly figures with their share mirrors, as T17A writes them.
*/

/**
 * An approved proposal over 2026, with a funding agreement.
 *
 * @param  array<string, mixed>  $attributes
 */
function donorReportProposal(array $attributes = [], bool $internal = false, bool $withAgreement = true): Proposal
{
    return Activity::withoutRecording(function () use ($attributes, $internal, $withAgreement): Proposal {
        $donor = Donor::factory()->create(['is_internal' => $internal]);
        $proposal = Proposal::factory()->running()->create([
            'donor_id' => $donor->id,
            'planned_date_begin' => '2026-01-01',
            'planned_date_end' => '2026-12-31',
            'actual_date_begin' => '2026-01-01',
            'actual_date_end' => '2026-12-31',
            ...$attributes,
        ]);

        if ($withAgreement) {
            DonorProposal::factory()->create(['proposal_id' => $proposal->id, 'donor_id' => $donor->id, 'external_project_number' => 'UN-77']);
        }

        return $proposal->fresh();
    });
}

/**
 * An Active proposal of the donor (a new real donor when none is given) over
 * 2026, with a funding agreement, a center in the program, one target on a
 * library indicator and a validated January figure of 10. For the special
 * donor report builder (2026-12-09).
 *
 * @param  array<string, mixed>  $attributes
 * @return array{proposal: Proposal, center: ProposalLocation, target: PlanIndicator, library: LibraryIndicator}
 */
function specialReportProposal(Program $program, ?Donor $donor = null, array $attributes = [], bool $withAgreement = true): array
{
    $donor ??= Activity::withoutRecording(fn (): Donor => Donor::factory()->create(['is_internal' => false]));
    $proposal = Activity::withoutRecording(function () use ($donor, $attributes, $withAgreement): Proposal {
        $proposal = Proposal::factory()->running()->create([
            'donor_id' => $donor->id,
            'status' => ProposalStatus::Active,
            'planned_date_begin' => '2026-01-01',
            'planned_date_end' => '2026-12-31',
            'actual_date_begin' => '2026-01-01',
            'actual_date_end' => '2026-12-31',
            ...$attributes,
        ]);

        if ($withAgreement) {
            DonorProposal::factory()->create(['proposal_id' => $proposal->id, 'donor_id' => $donor->id, 'external_project_number' => 'UN-'.$proposal->id]);
        }

        return $proposal->fresh();
    });
    $center = donorReportCenter($proposal, program: $program);
    $library = LibraryIndicator::factory()->create();
    $target = donorReportTarget($proposal, $center, $library, '100');
    donorReportFigures($center, '2026-01', $library, [$target->id => ['value' => 10]]);

    return ['proposal' => $proposal->fresh(), 'center' => $center, 'target' => $target, 'library' => $library];
}

/**
 * A center of the proposal with its beneficiaries: the location row that
 * holds `target_beneficiaries` (what the aggregator reads, Y-11, Y-16) and a
 * report template at the row's place (Y-02). Y-18: the row is the center; no
 * project stands behind it.
 */
function donorReportCenter(Proposal $proposal, DonorAttribution $attribution = DonorAttribution::Shared, ?int $beneficiaries = 100, ?Program $program = null): ProposalLocation
{
    return Activity::withoutRecording(function () use ($proposal, $attribution, $beneficiaries, $program): ProposalLocation {
        $row = ProposalLocation::factory()->complete()->create([
            'proposal_id' => $proposal->id,
            'program_id' => ($program ?? Program::factory()->create(['donor_attribution' => $attribution]))->id,
            'target_beneficiaries' => $beneficiaries,
        ])->fresh();

        templateAtRow($row);

        return $row;
    });
}

/**
 * The location row of the proposal at the center's place, created on first
 * ask. Two proposals may each have a row at one place (D-77), so a center
 * shared with a second proposal gets that proposal's own row, with its own
 * beneficiaries.
 */
function donorReportRow(Proposal $proposal, ProposalLocation $center, ?int $beneficiaries = null): ProposalLocation
{
    if ($center->proposal_id === $proposal->id) {
        return $center;
    }

    $row = ProposalLocation::query()
        ->where('proposal_id', $proposal->id)
        ->where('city_id', $center->city_id)
        ->where('program_id', $center->program_id)
        ->where('city_wide', $center->city_wide)
        ->get()
        ->first(fn (ProposalLocation $candidate): bool => $candidate->centerIds() === $center->centerIds());

    if ($row !== null) {
        if ($beneficiaries !== null) {
            $row->forceFill(['target_beneficiaries' => $beneficiaries])->save();
        }

        return $row;
    }

    return Activity::withoutRecording(function () use ($proposal, $center, $beneficiaries): ProposalLocation {
        $row = ProposalLocation::factory()->create([
            'proposal_id' => $proposal->id,
            'city_id' => $center->city_id,
            'program_id' => $center->program_id,
            'city_wide' => $center->city_wide,
            'responsible_employee_id' => $center->responsible_employee_id,
            'joined_on' => $center->joined_on,
            'stopped_on' => $center->stopped_on,
            'template_confirmed_at' => $center->template_confirmed_at,
            'target_beneficiaries' => $beneficiaries,
        ]);

        if (! $center->isWaitingForResponsible()) {
            $row->currentAssignment('responsible_employee_id')?->forceFill(['status' => AssignmentStatus::Acknowledged->value, 'responded_at' => now()])->save();
        }

        foreach ($center->centerIds() as $centerId) {
            $row->centers()->create(['center_id' => $centerId]);
        }

        return $row->fresh();
    });
}

/**
 * A target of the proposal on one center for a library indicator. Centers
 * share the proposal's one indicator instance per library entry (T13).
 *
 * @param  array<string, mixed>  $indicator
 */
function donorReportTarget(Proposal $proposal, ProposalLocation $center, LibraryIndicator $library, string $target = '100', array $indicator = []): PlanIndicator
{
    return Activity::withoutRecording(function () use ($proposal, $center, $library, $target, $indicator): PlanIndicator {
        $instance = Indicator::query()
            ->where('library_indicator_id', $library->id)
            ->whereHas('result', fn ($query) => $query->where('proposal_id', $proposal->id))
            ->first()
            ?? Indicator::factory()->create([
                'result_id' => Result::factory()->type(ResultType::Output)->create(['proposal_id' => $proposal->id, 'program_id' => null])->id,
                'library_indicator_id' => $library->id,
                'measure' => $library->measure,
                ...$indicator,
            ]);

        return PlanIndicator::factory()->forProposal($proposal)->create([
            'indicator_id' => $instance->id,
            'proposal_location_id' => donorReportRow($proposal, $center)->id,
            'target' => $target,
        ]);
    });
}

function donorReportMonth(ProposalLocation $center, string $month, MonthlyReportStatus $status = MonthlyReportStatus::Validated): MonthlyReport
{
    return Activity::withoutRecording(function () use ($center, $month, $status): MonthlyReport {
        $template = templateAtRow($center);
        $existing = MonthlyReport::query()
            ->where('report_template_id', $template->id)
            ->where('period', $month.'-01')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $factory = match ($status) {
            MonthlyReportStatus::Draft => MonthlyReport::factory(),
            MonthlyReportStatus::Submitted => MonthlyReport::factory()->submitted(),
            MonthlyReportStatus::Validated => MonthlyReport::factory()->validated(),
        };

        return $factory->create(['report_template_id' => $template->id, 'period' => $month.'-01']);
    });
}

/**
 * The figures of one month for one library line on one center: a share and
 * a mirror per target given, as T17A writes them.
 *
 * @param  array<int, array{value?: ?float, numerator?: ?float, denominator?: ?float, fixed?: ?int}>  $figures  keyed by plan indicator id
 * @return array<int, MonthlyReportLineShare> keyed by plan indicator id
 */
function donorReportFigures(ProposalLocation $center, string $month, LibraryIndicator $library, array $figures, MonthlyReportStatus $status = MonthlyReportStatus::Validated): array
{
    return Activity::withoutRecording(function () use ($center, $month, $library, $figures, $status): array {
        $report = donorReportMonth($center, $month, $status);
        $line = MonthlyReportLine::query()->firstOrCreate(
            ['monthly_report_id' => $report->id, 'library_indicator_id' => $library->id],
            ['entered_by' => 'project_team'],
        );
        $shares = [];

        foreach ($figures as $targetId => $figure) {
            $share = MonthlyReportLineShare::factory()->create([
                'monthly_report_line_id' => $line->id,
                'plan_indicator_id' => $targetId,
                'value' => $figure['value'] ?? null,
                'numerator' => $figure['numerator'] ?? null,
                'denominator' => $figure['denominator'] ?? null,
                'fixed_denominator' => $figure['fixed'] ?? null,
            ]);
            Report::factory()->create([
                'plan_indicator_id' => $targetId,
                'monthly_report_id' => $report->id,
                'monthly_report_line_share_id' => $share->id,
                'status' => $report->status->mirrorStatus(),
                'planned_date' => CarbonImmutable::parse($month.'-01')->endOfMonth()->toDateString(),
                'period_start' => $month.'-01',
                'period_end' => CarbonImmutable::parse($month.'-01')->endOfMonth()->toDateString(),
                'value' => $figure['value'] ?? null,
                'numerator' => $figure['numerator'] ?? null,
                'denominator' => $figure['denominator'] ?? null,
            ]);
            $shares[$targetId] = $share;
        }

        return $shares;
    });
}

/**
 * Two approved proposals with targets at one explicit reporting place: one
 * approved row of each at that place, with one responsible who acknowledged
 * the appointment (Y-17), and one target each on a shared monthly library
 * line. `row` is the first proposal's row, `rows` both.
 *
 * @return array{program: Program, row: ProposalLocation, rows: list<ProposalLocation>, proposals: list<Proposal>, targets: list<PlanIndicator>, library: LibraryIndicator, cityId: int, centerId: ?int, responsibleId: int}
 */
function placementFixture(bool $cityWide = false): array
{
    $program = Program::factory()->create();
    $cityId = insertHrCity();
    $centerId = $cityWide ? null : insertHrCenter($cityId);
    $responsibleId = insertHrEmployee($cityId);
    $proposals = [];
    $rows = [];
    $targets = [];
    $library = LibraryIndicator::factory()->create(['frequency' => 'monthly', 'collected_by' => 'project_team', 'measure' => 'numeric', 'denominator_basis' => null]);

    foreach (['First grant', 'Second grant'] as $name) {
        $proposal = Proposal::factory()->create([
            'name' => $name, 'status' => ProposalStatus::Approved,
            'actual_date_begin' => '2026-01-01', 'actual_date_end' => '2026-12-31',
            'planned_date_begin' => '2026-01-01', 'planned_date_end' => '2026-12-31',
        ]);
        $row = Activity::withoutRecording(fn (): ProposalLocation => ProposalLocation::factory()->approved()->create([
            'proposal_id' => $proposal->id,
            'city_id' => $cityId,
            'program_id' => $program->id,
            'city_wide' => $cityWide,
            'responsible_employee_id' => $responsibleId,
            'target_beneficiaries' => 100,
        ]));

        if ($centerId !== null) {
            $row->centers()->create(['center_id' => $centerId]);
        }

        $assignment = $row->currentAssignment('responsible_employee_id');

        if ($assignment !== null) {
            $assignment->forceFill(['status' => AssignmentStatus::Acknowledged->value, 'responded_at' => now()])->save();
        } else {
            Assignment::query()->create([
                'assignable_type' => 'proposal_location',
                'assignable_id' => $row->id,
                'field' => 'responsible_employee_id',
                'employee_id' => $responsibleId,
                'status' => AssignmentStatus::Acknowledged->value,
                'responded_at' => now(),
            ]);
        }

        $row = $row->fresh();
        $rows[] = $row;
        $targets[] = donorReportTarget($proposal, $row, $library);
        $proposals[] = $proposal;
    }

    return ['program' => $program, 'row' => $rows[0], 'rows' => $rows, 'proposals' => $proposals, 'targets' => $targets,
        'library' => $library, 'cityId' => $cityId, 'centerId' => $centerId, 'responsibleId' => $responsibleId];
}

/**
 * Add a matching installment to each unlinked transfer fixture.
 */
function scheduleInstallmentsForTransfers(DonorProposal ...$agreements): void
{
    foreach ($agreements as $agreement) {
        $sequence = (int) FundingAgreementInstallment::query()->where('funding_agreement_id', $agreement->id)->max('sequence');

        TransfersTracking::query()
            ->where('donor_proposal_id', $agreement->id)
            ->whereNull('installment_id')
            ->orderBy('id')
            ->get()
            ->each(function (TransfersTracking $transfer) use ($agreement, &$sequence): void {
                $installment = FundingAgreementInstallment::factory()->create([
                    'funding_agreement_id' => $agreement->id,
                    'sequence' => ++$sequence,
                    'amount' => $transfer->payment_amount,
                    'currency' => $transfer->amount_transfered_currency,
                    'scheduled_date' => ($transfer->scheduled_date ?? $transfer->transfer_date ?? now())->toDateString(),
                ]);

                $transfer->forceFill(['installment_id' => $installment->id])->saveQuietly();
            });
    }
}

/**
 * Fill every row of a monthly report's beneficiaries table with zeros and, so
 * a test of another part of the workflow can submit the report, give it the
 * one supporting file every report needs (`withFile: false` leaves it out).
 */
function fillBeneficiaries(MonthlyReport $report, bool $withFile = true): MonthlyReport
{
    if ($withFile && ! $report->files()->whereNull('monthly_report_activity_entry_id')->exists()) {
        Activity::withoutRecording(fn () => MonthlyReportFile::factory()->create(['monthly_report_id' => $report->id, 'uploaded_by' => auth()->id() ?? User::factory()]));
    }

    foreach (BeneficiaryLayout::rows(BeneficiaryLayout::forReport($report->fresh())) as $row) {
        MonthlyReportBeneficiary::query()->updateOrCreate(
            ['monthly_report_id' => $report->id, 'kind' => $row['kind'], 'age_group' => (string) $row['age_group']],
            ['male' => 0, 'female' => 0, 'with_disability' => 0],
        );
    }

    return $report;
}

/**
 * Validate a sent monthly report through both steps of the approval (Rami's
 * answers, 2026-12-04): the given MEAL officer approves it, then the MEAL
 * Manager slot holder gives the final approval; with the slot vacant, another
 * MEAL role holder does. Where the officer is the slot holder himself, his one
 * approval is final.
 */
function approveThroughBothSteps(MonthlyReport $report, User $officer): MonthlyReport
{
    test()->actingAs($officer);

    $managerEmployee = Slots::holderOf('meal_manager');

    if ($managerEmployee !== null && $officer->employee_id === $managerEmployee) {
        return app(ValidateMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Submitted);
    }

    app(ApproveMonthlyReportAsOfficer::class)->handle($report->fresh(), MonthlyReportStatus::Submitted);

    // With the slot vacant any MEAL role holder gives the final approval (D-12a); the slot stays vacant.
    $manager = $managerEmployee === null
        ? userWithRole('MEAL', insertHrEmployee(firstNameEn: 'Mia', lastNameEn: 'Meal'))
        : (User::query()->where('employee_id', $managerEmployee)->first() ?? userWithRole('MEAL', $managerEmployee));

    test()->actingAs($manager);

    return app(ValidateMonthlyReport::class)->handle($report->fresh(), MonthlyReportStatus::Submitted);
}
