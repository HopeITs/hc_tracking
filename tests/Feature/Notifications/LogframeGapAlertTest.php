<?php

use App\Enums\EventImportance;
use App\Enums\OversightMode;
use App\Enums\ResultType;
use App\Http\Middleware\SyncProgramsFromHr;
use App\Models\Activity;
use App\Models\Program;
use App\Models\Project;
use App\Models\Result;
use App\Models\User;
use App\Models\UserNotification;
use App\Notifications\Alerts\DataGapScanner;
use App\Notifications\Alerts\LogframeGapAlert;
use App\Notifications\Alerts\NotificationSettings;
use App\Notifications\EventCatalog;
use App\Notifications\SubjectLinks;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/*
| These tests count days on a Monday-to-Friday week with a 5 working day
| report deadline; the site default is now Sunday to Thursday and 3 days.
*/
beforeEach(fn () => app(NotificationSettings::class)->save(['working_days' => [1, 2, 3, 4, 5], 'monthly_report_due_working_days' => 5]));

/**
 * The logframe-missing alerts a user holds.
 *
 * @return Collection<int, UserNotification>
 */
function logframeAlertsFor(User $user): Collection
{
    return UserNotification::query()->forUser($user)->where('data', 'like', '%logframe_missing%')->get();
}

/**
 * A program-framework root for the program (proposal_id NULL).
 */
function programFrameworkRoot(Program $program): Result
{
    return Activity::withoutRecording(fn (): Result => Result::factory()->type(ResultType::Impact)->create(['program_id' => $program->id]));
}

beforeEach(function () {
    $this->meal = userWithRole('MEAL');
    $this->manager = mealManager();
    $this->program = Activity::withoutRecording(fn (): Program => Program::factory()->create());
});

/*
| Y-17: the four cases that created or moved a project through SaveProject
| went with that action (the [contract] drops `projects.create`: nothing
| creates a project by hand). A program's missing framework is still alerted
| by the daily scanner below and by CheckProgramLogframe on a new HR program;
| the deleted cases are named in the Y-17 handoff.
*/

test('the same gap is never alerted twice, and re-arms once a framework comes and goes', function () {
    $alert = app(LogframeGapAlert::class);

    expect($alert->notify([$this->program->id]))->toBe(2)
        ->and($alert->notify([$this->program->id]))->toBe(0);

    $root = programFrameworkRoot($this->program);
    expect($alert->notify([$this->program->id]))->toBe(0);

    Activity::withoutRecording(fn () => $root->delete());

    expect($alert->notify([$this->program->id]))->toBe(2)
        ->and(logframeAlertsFor($this->meal))->toHaveCount(2);
});

test('nobody without results.view is alerted', function () {
    Role::findByName('MEAL')->revokePermissionTo('results.view');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    app(LogframeGapAlert::class)->notify([$this->program->id]);

    expect(logframeAlertsFor($this->meal))->toHaveCount(0)
        ->and(logframeAlertsFor($this->manager))->toHaveCount(0);
});

test('ten programs at once give each recipient one grouped notification with the count', function () {
    $programs = Activity::withoutRecording(fn () => Program::factory()->count(9)->create())->push($this->program);

    expect(app(LogframeGapAlert::class)->notify($programs->modelKeys()))->toBe(2);

    $grouped = logframeAlertsFor($this->meal);

    expect($grouped)->toHaveCount(1)
        ->and($grouped->first()->data['key'])->toBe('notifications.alerts.logframe_missing.grouped')
        ->and($grouped->first()->data['params']['count'])->toBe(10)
        ->and(app(SubjectLinks::class)->urlFor($grouped->first()))->toBe(route('results.index'))
        ->and(app(LogframeGapAlert::class)->notify($programs->modelKeys()))->toBe(0);
});

test('a single alert names the program and opens its pre-filled create form', function () {
    app(LogframeGapAlert::class)->notify([$this->program->id]);

    $notification = logframeAlertsFor($this->meal)->first();

    expect($notification->data['key'])->toBe('notifications.alerts.logframe_missing.single')
        ->and($notification->data['params']['subject'])->toBe($this->program->name)
        ->and($notification->data['link'])->toMatchArray(['route' => 'results.index'])
        ->and($notification->data['link']['parameters'])->toEqualCanonicalizing(['program' => $this->program->id, 'create' => 1]);

    // MySQL's JSON column stores object keys in its own order, so compare the parts, not the string.
    $url = app(SubjectLinks::class)->urlFor($notification);
    parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);

    expect(parse_url((string) $url, PHP_URL_PATH))->toBe(parse_url(route('results.index'), PHP_URL_PATH))
        ->and($query)->toEqual(['program' => (string) $this->program->id, 'create' => '1']);
});

describe('the daily rule', function () {
    test('flags programs with open projects and no framework, once', function () {
        Activity::withoutRecording(fn () => placeRowFrom(['program_id' => $this->program->id], 'active'));
        $framed = Activity::withoutRecording(fn (): Program => Program::factory()->create());
        programFrameworkRoot($framed);
        Activity::withoutRecording(fn () => placeRowFrom(['program_id' => $framed->id]));
        $closed = Activity::withoutRecording(fn (): Program => Program::factory()->create());
        Activity::withoutRecording(fn () => placeRowFrom(['program_id' => $closed->id], 'closed'));
        $monday = CarbonImmutable::parse('2026-09-21 06:00');

        app(DataGapScanner::class)->scan($monday);
        app(DataGapScanner::class)->scan($monday->addDay());

        expect(logframeAlertsFor($this->meal)->pluck('subject_id')->all())->toBe([$this->program->id]);
    });

    test('sends nothing on a non-working day', function () {
        Activity::withoutRecording(fn () => placeRowFrom(['program_id' => $this->program->id], 'active'));

        app(DataGapScanner::class)->scan(CarbonImmutable::parse('2026-09-20 06:00')); // Sunday

        expect(logframeAlertsFor($this->meal))->toHaveCount(0);
    });
});

describe('a program new to tracking', function () {
    /**
     * The question used to be asked for the rows the HR mirror inserted behind
     * everyone's back. Since W-34b (D-68) nothing creates a program on its own
     * except the one-time import, so that is what asks; the human path gets it
     * in W-34b slice 2, when `SaveProgram` exists.
     *
     * The HR id below is pinned well clear of the tracking ids: the two
     * databases number their rows independently, and the import matches on the
     * id, so a program that happened to share an id with `$this->program`
     * would read as an update rather than something new.
     */
    $hrOnlyProgram = fn (): int => tap(9001, fn (int $id) => DB::connection('hr')->table('programs')
        ->insert(['id' => $id, 'name' => 'Study Zone', 'code' => '008', 'slug' => 'study-zone', 'is_active' => true]));

    test('is asked about when the import brings it over from HR', function () use ($hrOnlyProgram) {
        $newId = $hrOnlyProgram();

        $this->artisan('programs:import-from-hr', ['--apply' => true])->assertExitCode(0);

        expect(logframeAlertsFor($this->meal)->pluck('subject_id')->all())->toBe([$newId]);
    });

    test('is not asked about again on a second import', function () use ($hrOnlyProgram) {
        $hrOnlyProgram();

        $this->artisan('programs:import-from-hr', ['--apply' => true])->assertExitCode(0);
        $this->artisan('programs:import-from-hr', ['--apply' => true])->assertExitCode(0);

        expect(logframeAlertsFor($this->meal))->toHaveCount(1);
    });

    test('a dry run asks about nothing', function () use ($hrOnlyProgram) {
        $hrOnlyProgram();

        $this->artisan('programs:import-from-hr')->assertExitCode(0);

        expect(logframeAlertsFor($this->meal))->toHaveCount(0);
    });

    test('a sync of the HR managers alerts for nothing', function () {
        insertHrProgram('Study Zone');
        Cache::forget(SyncProgramsFromHr::CacheKey);

        (new SyncProgramsFromHr)->handle(Request::create('/'), fn () => new Response);

        expect(logframeAlertsFor($this->meal))->toHaveCount(0);
    });
});

test('the catalog carries the key as a MEAL and management digest', function () {
    $entry = EventCatalog::all()['program.logframe_missing'];

    expect($entry['module'])->toBe('results')
        ->and($entry['importance'])->toBe(EventImportance::Digest)
        ->and($entry['oversight'])->toBe(OversightMode::All)
        ->and($entry['direct'])->toBe('scanner');
});
