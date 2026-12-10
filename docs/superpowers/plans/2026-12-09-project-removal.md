# Project removal → centers inside proposals: implementation plan

> **For agentic workers:** this plan is executed by parallel subagents, one
> package each. Every package owns a **disjoint set of files**: never edit a
> file another package owns (the ownership table below is the contract). If
> you need a change in someone else's file, write it under "Requests to other
> packages" in your final report instead.

**Goal:** remove the Projects directory, the project page and the location
row's own lifecycle. A center becomes a place inside its proposal, managed
from a new folded **Centers** section on the proposal page.

**Architecture:**
- P0 (foundation) lands first. It contains the migrations, the
  `ProposalLocation` model, the `LocationState` enum, the period rule, the
  factory, the test helpers and the legacy redirect route.
- Packages A–H then convert their own files against the P0 interfaces below.
- Package I sweeps up afterwards: lang files, the guard test, and deleting
  `ProjectStatus`.

**Tech stack:** Laravel 13, Livewire 4 (single-file ⚡ components), Flux,
Pest, MySQL 8 or MariaDB.

**Spec:** `docs/superpowers/specs/2026-12-09-project-removal-design.md`.
Read it in full before you start.

## Global constraints

- **PHP:** run it through `./php.cmd` from Git Bash, never bare `php`.
  Examples: `./php.cmd artisan …`, `./php.cmd vendor/bin/pest …`.
- **Your own test database.** Every package runs Pest **only** against its
  own database: `DB_DATABASE=hc_tracking_<pkg>_test ./php.cmd vendor/bin/pest --compact <files>`
  (for example `hc_tracking_a_test`). Never use the default
  `hc_tracking_test`, and never run the full suite. Run only the files you
  changed or that cover your code.
- **Git and servers:** never commit, stash, switch branch or reset. Never run
  `migrate` against `hc_tracking` (the developer's database). Never start a
  dev server.
- **Deleting tests:** never delete a test file or a test case. If a test only
  checks behaviour the spec removes, leave it and list it, with the reason,
  in your report under **"Tests to delete (needs approval)"**.
- **Rules first:** before you edit any file, read
  `.ai/rules/index.md` and every rule file whose globs match it.
- **Words in the UI:** in English a place is a **"center"**, in Arabic
  **"مركز"**. Never "project" or "مشروع" in new UI text. Arabic plurals use
  explicit ranges, as the existing lang files do.
- **Lang files:**
  - Never edit `lang/*/projects.php`; package I retires it.
  - You may keep calling `__('projects.x')` for a string that survives. I
    moves those keys later.
  - New strings go only into the lang files your package owns.
- **House style:** red `#be1f24` and greys only, cards and folds, calm, and
  nothing shown unless it is needed. Every click must feel instant: cap the
  rendered rows and keep query counts flat.
- **Code style:** follow `CLAUDE.md`. That means curly braces, explicit
  return types, PHPDoc over inline comments, and
  `vendor/bin/pint --dirty --format agent` before you report.

## Review focus (the failure modes most likely to bite)

1. **A row with several HR centers, one stopped.** The row stays running, and
   only that center's monthly reports stop after its `stopped_on` month.
   Owner: C.
2. **An old link** (`/projects/{slug}`, a stored notification link, the
   desk's recent records). It must land on the proposal with that center in
   view, never on a 404 or a 500. Owners: P0 and F.
3. **A Team Member opening a draft proposal** through a re-pointed link. They
   get a 403, while a funded proposal opens. Owner: G.
4. **Saved desk layouts** holding the removed cards. The desk still renders.
   Owner: E.
5. **Migrated running centers whose acceptance was still pending.** They are
   still running after the data step, not "waiting for responsible". Owner: P0.

---

## P0 · Foundation (built first, by the lead; packages code against it)

### Files P0 owns
- New migrations: `database/migrations/2026_12_09_*`.
- Models: `app/Models/ProposalLocation.php`,
  `app/Models/ProposalLocationCenter.php`, and
  `app/Models/ProjectActivityStatus.php` → `LocationActivityStatus.php`.
  The class rename is applied repo-wide by P0.
- `app/Enums/LocationState.php` (new).
- The center factories: `database/factories/ProposalLocationFactory.php`, and
  `ProjectActivityStatusFactory.php` → `LocationActivityStatusFactory.php`.
- `tests/Pest.php`.
- `routes/web.php`.
- `app/Http/Controllers/LegacyCenterRedirectController.php` (new).
- `app/Support/Locations/{LocationFromSlug,ProjectRedirects}.php` (deleted).
- `app/Models/Proposal.php`.
- Tests: `tests/Feature/Locations/{LocationPeriodTest,CenterDatesMigrationTest,LegacyCenterRedirectTest}.php`,
  plus `ProjectRedirectTest` and `DropProjectsTablesTest` for conversion.

### Schema after P0

Column changes:
- **`proposal_locations` gains** `joined_on` date null, `stopped_on` date
  null, `stopped_reason` varchar(500) null, and `template_confirmed_at`
  timestamp null.
- **`proposal_locations` loses** `status`, `start_date`, `end_date`,
  `description` and `slug`.
- **`proposal_location_centers` gains** `joined_on`, `stopped_on` and
  `stopped_reason`.

Tables:
- `location_redirects`, holding `slug` (unique) and `proposal_location_id`
  (FK, cascade), replaces `project_redirects`.
- `project_activity_statuses` is renamed to `location_activity_statuses`.

The data step runs once:
- **Joined dates:** `joined_on` is filled only when the old start is later
  than the proposal's start.
- **Stopped dates:** `stopped_on` is filled only for closed or archived
  rows. The date is that of their last `project.closed` or
  `project.archived` activity, otherwise `updated_at`.
- **Template gate:** `template_confirmed_at` is set for active, closed and
  archived rows, from `updated_at`.
- **Acceptance gate:** the pending responsible acceptance is marked
  acknowledged for rows that were approved, active, closed or archived.
- Rows with HR centers have their row dates copied onto each center, then
  cleared from the row.

### Interfaces P0 produces (use exactly these names)

```php
// app/Enums/LocationState.php — replaces ProjectStatus everywhere
enum LocationState: string {
    case NotFunded = 'not_funded';                  // proposal not approved by the donor (incl. rejected)
    case Declined = 'declined';                     // responsible refused; every change is blocked
    case WaitingForResponsible = 'waiting_for_responsible';
    case WaitingForTemplate = 'waiting_for_template';
    case NotStarted = 'not_started';                // before its period starts
    case Running = 'running';
    case Stopped = 'stopped';                       // stopped_on passed (every center, for a row with centers)
    case Ended = 'ended';                           // proposal in final reports / completed, or its period ended
    public function label(): string;                // __('centers.state.<value>')
    public function icon(): string;                 // a heroicon name
    public function tone(): string;                 // 'neutral' | 'progress' | 'warn' | 'critical' | 'done'
    public function isOpen(): bool;                 // everything except Stopped, Ended and a rejected proposal
}

// app/Models/ProposalLocation.php (status / start_date / end_date / description / slug are GONE)
public function periodStart(): ?CarbonImmutable;   // joined_on ?? proposal start; with HR centers: earliest center start
public function periodEnd(): ?CarbonImmutable;     // stopped_on ?? proposal end; with HR centers: latest center end
/** @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable} */
public function periodForCenter(?int $centerId): array;   // one HR center's window; null = the row's own
public function hasStopped(?CarbonImmutable $on = null): bool;
public function isWaitingForResponsible(): bool;  // owner assignment not acknowledged (and not rejected)
public function isWaitingForTemplate(): bool;     // template_confirmed_at is null
public function state(?CarbonImmutable $on = null): LocationState;
public function isRunning(?CarbonImmutable $on = null): bool;     // state() === Running
public function isOpen(): bool;                    // state()->isOpen()
public function url(): string;                     // proposals.show + '#center-{id}'
public static function urlFor(int $proposalId, int $locationId): string;
public function markTemplateConfirmed(): void;     // sets template_confirmed_at once (no-op when set)
// scopes (#[Scope]): running(?CarbonImmutable $on = null), open(), stopped(?CarbonImmutable $on = null),
//                    waitingForTemplate(), paused(), notPaused()   (paused/notPaused unchanged)
// activityModule() returns 'locations'; recordActivity() unchanged.

// app/Models/ProposalLocationCenter.php
// + joined_on, stopped_on (date casts), stopped_reason
public function hasStopped(?CarbonImmutable $on = null): bool;

// app/Models/Proposal.php
public function periodStart(): ?CarbonImmutable;   // actual_date_begin ?? planned_date_begin
public function periodEnd(): ?CarbonImmutable;     // extended_date_end ?? actual_date_end ?? planned_date_end
```

The factory and test helpers keep their state names, now mapped onto facts:
- `approved()`: the responsible acknowledged, and the proposal is approved.
- `active()`: `approved()`, plus `template_confirmed_at`.
- `stopped()` (new), with `closed()` and `archived()` as aliases: `active()`,
  plus `stopped_on` = 1 Dec 2026 and a reason.
- `waitingForTemplate()` (new).

In the helpers:
- `placeRow([...])` and `placeRowFrom([...], $state)` translate an old
  `status` key into those states.
- `start_date` and `end_date` become the proposal's planned dates.
- `description` is ignored.

### Routes after P0
- `projects.index`, `projects.show` and `projects.files.download` are gone.
- `GET projects/{slug}` → `LegacyCenterRedirectController`, named
  `legacy.center`. It reads `location_redirects`, answers 301 to
  `ProposalLocation::url()`, and gives a 404 for an unknown slug.

---

## Packages (start once P0 is in; A and G may start before it)

Each package:
1. Reads the spec, this plan and its rule files.
2. Converts every owned file listed below, and any file it finds by grep
   that clearly belongs to the same area. A file that belongs to no package
   goes in the report.
3. Converts the test files of its area.
4. Runs those tests on its own database and makes them pass.
5. Reports:
   - files changed and deleted;
   - test results;
   - tests to delete (needs approval);
   - requests to other packages;
   - anything not done.

### A · The project screens go
- **Owns:**
  - `resources/views/pages/projects/**` (delete all of it);
  - `app/Livewire/Concerns/Projects/**` (delete);
  - `app/Http/Controllers/ProjectFileDownloadController.php` (delete);
  - `app/Support/ProjectPace.php`, deleted if only the deleted screens use it.
    A use that survives elsewhere means rename it `LocationPace` and repoint
    the callers.
  - `resources/views/components/projects/**`: move what other code still
    uses to `resources/views/components/centers/**` with the same file
    names (`<x-centers.sector-picker>` and so on), and delete the rest.
  - `resources/views/components/ui/{project-funding-badge,project-number,blocked-badge}.blade.php`:
    rename to a center name if still used, otherwise delete;
  - `app/Http/Middleware/RemembersRecentRecord.php`;
  - `app/Http/Controllers/{ActivityPlanExportController,PlanUpdateExportController,ReportFileDownloadController}.php`.
- **Tests:** every test of the project directory, the project page, the
  Story, project files, project authorization, sectors on the page, the
  funding badge, the draft lifecycle, closing projects, the project center,
  project indicators and `ProjectPace`.
  - A test that only tests a deleted screen goes on the deletion list.
  - A test that tests a rule that survives is converted to the new place.

### B · The proposal's Centers section
- **Owns:**
  - `resources/views/pages/proposals/**`;
  - `app/Livewire/Concerns/Proposals/**`;
  - `resources/views/components/proposals/**`;
  - `app/Livewire/Concerns/RespondsToPlaceAssignments.php`;
  - `app/Actions/Locations/{SaveLocationDetails,SyncLocationSectors}.php`;
  - new `app/Actions/Locations/StopLocation.php`;
  - `app/Http/Controllers/ProposalFileDownloadController.php`;
  - `lang/{en,ar}/centers.php` (new; B also writes the
    `centers.state.<value>` labels for `LocationState`);
  - `lang/{en,ar}/proposals.php`.
- **Build:**
  - **The folded Centers section** (spec §6.3): a new `centers` entry in
    `FoldsProposalSections`, and a partial `_sec-centers.blade.php`.
    - One card per row. HR centers are lines inside the card.
    - The card shows its state word, counts and the tasks fold.
    - Old `?tab=projects`, `?ptab=projects` and `#center-{id}` links open
      it.
  - **Edit** (`SaveLocationDetails`, trimmed to `joined_on`, sectors and the
    working week).
  - **`StopLocation`:**
    ```php
    handle(ProposalLocation $row, ?int $centerId, ?CarbonImmutable $on, ?string $reason): void
    ```
    - A null `$on` un-stops.
    - It authorizes through the policy ability `stop` (G writes it).
    - It records `location.stopped` or `location.restarted`.
  - **Remove the embedded mode** of `proposals.show` (`$embedded`, the tab
    strip, `_story-proposal` users, tab partials used only by the strip) and
    the old Projects tab partials.
- **Tests:** every `Proposal*` test that touches the Projects tab, the
  locations chapter, the embedded mode or `RespondsToPlaceAssignments`. Also
  new tests:
  - `CentersSectionTest`: card states, counts, old-link anchors, a flat query
    count for 20 rows, en and ar;
  - `StopLocationTest`: rights, BOLA, one HR center of several, un-stopping.

### C · Lifecycle and reporting backend
- **Owns:**
  - `app/Actions/Locations/{ActivateLocation,ApproveLocationFromProposal,ArchiveLocation,CloseLocation,ReopenLocationAsDraft,RestoreLocation}.php`
    (delete);
  - `app/Actions/Proposals/{ApproveProposal,ExtendProposal,MaterialiseProposalLocations,TransitionProposal}.php`;
  - `app/Actions/ReportTemplates/**`;
  - `app/Events/**` and `app/Listeners/**`;
  - `app/Support/Locations/LocationPeriods.php` (delete);
  - `app/Support/{ApprovalFollowUp,MonthlyReportActivities,MonthlyReportActivityStatuses,MonthlyReportNames,MonthlyReportPeriods,PlanNotifier,ProgramImport,ProposalOwnerNotifier,ReportTemplateQueue,ResultsChain,StrategicPlanNotifier}.php`;
  - `app/Support/Reporting/**`;
  - `app/Console/Commands/**`;
  - `app/Models/{Assignment,DonorProposal,Program,ScheduleBaseline}.php`;
  - `app/Observers/**`;
  - `lang/{en,ar}/report_templates.php` and `lang/{en,ar}/monthly_reports.php`.
- **Build:**
  - **`ConfirmReportTemplate`.** It calls `$row->markTemplateConfirmed()`
    instead of `ActivateLocation`. It keeps the proposal Approved → Active
    move (with its status note), which now happens when every open row of
    the proposal has its template confirmed.
  - **Acknowledgement.** Acknowledging a responsible no longer approves
    anything: `ProposalLocation::assignmentAcknowledged()` becomes a no-op,
    and P0 does that.
  - **The grant window.** `ExtendProposal` and `ApproveProposal` no longer
    widen any row dates, because a row follows the proposal.
  - **Monthly report periods.** `MonthlyReportPeriods`, the template queue
    and prefill use `periodForCenter()`, and reports are due only inside the
    center's period.
  - **The readers.** Every other `ProjectStatus` reader in the files above
    moves to `LocationState` and the P0 scopes.
- **Tests:** `ConfirmReportTemplate*`, `MonthlyReport*`, `ReportTemplate*`,
  `ProposalTransition*`, `ProposalExtension*`, `ApproveProposal*`,
  `Materialise*`, the period tests, the Program/Strategy rollups that read
  location state, and `RespondsToPlaceAssignments` acknowledgement (only the
  backend side).

### D · Links and displays on every other page
- **Owns:**
  - `resources/views/pages/{admin,annual-plans,calendar,donor-reports,donors,funding-agreements,indicators,programs,reports,risks,strategies,targets,tasks,transfers}/**`;
  - `resources/views/components/{ui,donor-reports}/**`, except the files A
    owns;
  - `app/Livewire/Concerns/{Calendar,FundingAgreements,Programs,Reports,Results,Targets,Indicators,AnnualPlans,Donors,Strategies,Tasks,Risks}/**`;
  - `app/Livewire/Concerns/{BuildsPortfolioGantt,BuildsProposalPlanGantt}.php`;
  - `app/Livewire/Concerns/BuildsProjectGantt.php` → `BuildsLocationGantt.php`;
  - the lang files of those pages (`calendar`, `targets`, `indicators`,
    `programs`, `donors`, `funding_agreements`, `strategies`, `tasks`,
    `risks`, `transfers`, `annual_plans`, `cities` and similar).
- **Build:**
  - Every `route('projects.show', …)` becomes `$row->url()` or
    `ProposalLocation::urlFor(...)`.
  - Every `ProjectStatus` display becomes `LocationState`.
  - The words "project" and "Projects" on these pages become "center" and
    "Centers".
- **Tests:** the tests of those pages (calendar, targets, indicators,
  programs, donors, funding agreements, strategies, tasks, risks, transfers,
  annual plans, admin cities, donor reports).

### E · Desk
- **Owns:**
  - `resources/views/components/desk/**`;
  - `app/Support/Desk/**`;
  - `app/Livewire/Concerns/{Desk,Dashboard}/**`;
  - `resources/js/desk-*.js`;
  - `lang/{en,ar}/desk*.php`.
- **Build:** delete the `projects` card, the `flow` card, Glance's "running"
  figure, `ProjectStage`, and the Ask, Shortcuts and Destinations project
  entries. A saved layout that holds a removed card renders without it.
  Any other card that read `ProjectStatus` moves to `LocationState`.
- **Tests:** `tests/Feature/Desk/**` and the desk catalogue and layout tests.

### F · Notifications
- **Owns:**
  - `app/Notifications/**`;
  - `config/notifications.php`;
  - `lang/{en,ar}/notifications.php` and the activity-label lang files;
  - a new migration, `2026_12_09_2*_rename_project_event_keys`.
- **Build:**
  - **Event keys.** `project.*` becomes `location.*`. Kept: the owner and
    assignment events, `reassign`, `sectors_changed`, `baseline_saved`,
    `period_changed`, `stopped` (was `closed`) and the new `restarted`.
    Dropped as live events, but labelled for history: activated, approved,
    archived, created, deleted, ended, reopened, restored, started and
    status_changed.
  - **The migration** rewrites the stored keys in `activities.event`, the
    activity module `projects` → `locations`, `notifications` data and the
    notification settings.
  - **Cleanup:** delete `ProjectDatesScanner`, merge `ProjectRecipients`
    into `LocationOwnedRecipients`, and make `SubjectLinks` and
    `QuickActions` use `ProposalLocation::url()`.
  - `EventCatalogCoverageTest` ends green.
- **Tests:** `tests/Feature/Notifications/**` and `EventCatalog*`.

### G · Access
- **Owns:**
  - `config/access-control.php`;
  - `app/Policies/**`;
  - the permission label lang files;
  - `database/seeders/RolesAndPermissionsSeeder.php`;
  - a new migration that syncs the stored permissions, if permissions are
    stored in the database.
- **Build:**
  - **Removed:** `projects.view`, `projects.create`, `projects.update`,
    `projects.delete`.
  - **Added:**
    - `proposals.manage-centers`, for Managers and the General Manager;
    - `proposals.view-funded`, for Team Member, Media Team, MEAL and
      Managers. It opens a proposal whose status `isApprovedByDonor()`.
  - **`ProposalLocationPolicy`:**
    - `update` covers manage-centers, the responsible and the program
      manager (`ownedLocationIds`);
    - new `stop`, for manage-centers and the program manager;
    - `reassign` uses manage-centers;
    - `activate`, `reopenAsDraft`, `restore` and `delete` go;
    - `viewAny` and `view` follow the proposal's `view`.
  - **`ProposalPolicy::view`** gains the funded arm.
- **Tests:** `tests/Feature/AccessControl/**`, `PolicyCoverageTest`,
  `AccessControlCatalogTest` and permission seeder tests. Also new tests:
  each role opens a funded proposal and gets a 403 on a draft, and money
  stays hidden.

### H · Seeders and the other factories
- **Owns:** `database/seeders/**` (except `RolesAndPermissionsSeeder`) and
  `database/factories/**` (except the two P0 factories).
- **Build:**
  - `RealProjectsSeeder` → `RealPlacesSeeder`.
  - Seeders write the new facts (joined/stopped, template confirmed,
    acknowledged) instead of the status and dates.
  - `DB_DATABASE=hc_tracking_seed_h ./php.cmd artisan migrate:fresh --seed --no-interaction`
    runs clean. That database is H's only.
- **Tests:** `DatabaseSeederTest` and the showcase seeder tests.

### I · Sweep (after A–H report)
- **Lang:**
  - Every surviving `__('projects.*')` key moves to `centers.php` (or its
    page's file), and `lang/{en,ar}/projects.php` is deleted.
  - "Project" words in `common.php` and other files become center words.
- **Code:** delete `ProjectStatus`, and fix anything still naming it.
- **Guard test:** `NoProjectsGuardTest` gains a check that nothing outside
  merged migrations names `ProjectStatus`, `projects.show`, `pages::projects`
  or `Concerns\Projects`, and no lang value says "project" or "مشروع".
- **Tests:** the leftover tests nobody owned.

### Final (lead)
- A read-only reviewer goes over the whole diff.
- Then one combined run of every touched test file on one database.
- Then the report to the user, with the list of tests to delete for their
  approval.
