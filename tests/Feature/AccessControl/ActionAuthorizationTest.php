<?php

use Illuminate\Support\Facades\File;

/*
| Every class in app/Actions/{Reports,Transfers,Donors,FundingAgreements,Tasks,Locations,Proposals,IndicatorLibrary,ReportTemplates} is the single
| entry point for a sensitive write, so each must authorize itself: a caller
| (a Livewire page, a command, a job) can then never skip the check.
*/

/**
 * contracts.md §6 stubs: frozen signatures whose body only throws, so they have
 * nothing to authorize yet. The task that implements one removes it here; the
 * stub test below fails as soon as a listed file stops being a stub.
 *
 * @return list<string>
 */
function lifecycleActionStubs(): array
{
    return [];
}

/**
 * Helper actions that are only ever called from inside another action's
 * transaction, after that action has authorized the person (contracts.md §6:
 * "No Gate: the caller has already authorised"). They may read the signed-in
 * user for the activity actor, unlike a system action. The test below keeps
 * the exemption honest: it fails if any caller stops authorizing.
 *
 * @return list<string> action file => the actions that call it
 */
function callerAuthorizedActions(): array
{
    return [
        'Tasks/SyncReportTask.php' => [
            'FundingAgreements/MarkDonorReportSubmitted.php',
            'FundingAgreements/DeleteDonorReport.php',
            'DonorReports/SaveDonorReportSnapshot.php',
        ], // W-13 (D-64): keeps a donor report's task in step with the report
    ];
}

/**
 * Actions run only by a queued listener after an event that the person's own,
 * already authorized action raised (a proposal's status move). There is no
 * request to refuse at that point, so a Gate check would only fail the job.
 * The test below keeps each one honest: its listener must be its only caller.
 *
 * @return array<string, string> action file => the listener that runs it
 */
function eventDrivenActions(): array
{
    return [
        'Proposals/CreateStageTasks.php' => 'Listeners/CreateStageTasksOnStatusChanged.php', // W-12 (D-63): stage templates open department tasks
    ];
}

/**
 * Actions that refuse with a value instead of a 403: they check with
 * Gate::denies() and return false, so the caller can quietly undo a gesture.
 * The test below keeps each one honest: it must still call Gate::denies().
 *
 * @return list<string>
 */
function softRefusalActions(): array
{
    return [
        'Tasks/RescheduleTask.php', // a refused calendar drop snaps the card back to its day
    ];
}

it('authorizes inside every sensitive action', function (string $directory) {
    $files = File::files(app_path("Actions/{$directory}"));
    $stubs = [...lifecycleActionStubs(), ...array_keys(callerAuthorizedActions()), ...softRefusalActions(), ...array_keys(eventDrivenActions())];

    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        if (in_array("{$directory}/{$file->getFilename()}", $stubs, true)) {
            continue;
        }

        // Gate::forUser($actor)->authorize( counts too: actions that take the
        // acting user as an argument (SaveProposal) authorize that user.
        expect(File::get($file->getPathname()))->toMatch('/Gate::(forUser\([^)]*\)->)?authorize\(/');
    }
})->with(['Reports', 'Transfers', 'Donors', 'FundingAgreements', 'Tasks', 'Locations', 'Proposals', 'IndicatorLibrary', 'ReportTemplates', 'DonorReports']);

it('exempts a caller-authorized action only while every caller authorizes', function () {
    foreach (callerAuthorizedActions() as $action => $callers) {
        expect(File::get(app_path("Actions/{$action}")))->not->toContain('Gate::');

        foreach ($callers as $caller) {
            expect(File::get(app_path("Actions/{$caller}")))
                ->toMatch('/Gate::(forUser\([^)]*\)->)?authorize\(/')
                ->toContain(pathinfo($action, PATHINFO_FILENAME));
        }
    }
});

it('exempts an event-driven action only while its listener is its only caller', function () {
    foreach (eventDrivenActions() as $action => $listener) {
        $class = pathinfo($action, PATHINFO_FILENAME);
        $callers = collect([...File::allFiles(app_path()), ...File::allFiles(resource_path('views'))])
            ->filter(fn ($file): bool => str_contains(File::get($file->getPathname()), $class.'::class'))
            ->map(fn ($file): string => str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname()))
            ->values()
            ->all();

        expect($callers)->toBe([$listener]);
    }
});

// A loop, not a dataset: Pest rejects an empty dataset, and the list empties as tasks land.
it('exempts only actions that are still contract stubs', function () {
    foreach (lifecycleActionStubs() as $stub) {
        expect(File::get(app_path("Actions/{$stub}")))->toContain("throw new LogicException('Implemented in T");
    }

    expect(lifecycleActionStubs())->toBeArray();
});

it('keeps deletes out of the Livewire form traits', function (string $file) {
    expect(File::get(app_path("Livewire/Concerns/{$file}")))
        ->not->toMatch('/->(delete|forceDelete)\(/');
})->with(['ManagesReportForm.php', 'ManagesTransferForm.php', 'ManagesAgreementForm.php', 'ManagesDonorForm.php']);

it('keeps every soft-refusal action checking the gate', function () {
    foreach (softRefusalActions() as $action) {
        expect(File::get(app_path("Actions/{$action}")))->toContain('Gate::denies(');
    }
});
