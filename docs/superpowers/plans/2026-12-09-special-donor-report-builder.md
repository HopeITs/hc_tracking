# Special Donor Report Builder Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Rebuild `donor-reports.compose` as a live builder for special donor reports: program → several same-donor Active proposals → locked-to-grant months → chosen parts/indicators/centers → saved and tracked.

**Architecture:** Keep `donor_reports.donor_proposal_id` as the lead agreement, and add `series`, `program_id` and a pivot of all agreements. A new compose action wraps the existing `DonorReportAggregator` once per proposal (restricted to the program's locations) into a `schema_version: 2` snapshot. Readers branch on that version.

**Tech Stack:** Laravel 13, Livewire 4 single-file pages, Flux, Tailwind v4, Alpine, Pest, PHP 8.5 (`.\php.cmd`).

**Spec:** `docs/superpowers/specs/2026-12-09-special-donor-report-builder-design.md`

## Global Constraints

- Colours: `#be1f24` plus the app's grey tokens only. Red only where it guides. Red text uses `text-status-critical` (views.md).
- Every visible string goes through `lang/en/donor_reports.php` **and** `lang/ar/donor_reports.php` (views-enums.md).
- Never `@php(...)` one-liners (views.md). Pages are split into partials (pages.md). Hide money, keep names (pages.md).
- Active proposal = `status === ProposalStatus::Active`, donor `is_internal = false`, `kind = ProposalKind::Project`, visible through `ComposeDonorReport::visibleProposals()`.
- Gate: `reports.aggregate` on the page, the compose call and save. Finance only for `funding-agreements.view`.
- Months are `Y-m`. Selectable months run from the earliest `actual_date_begin` to `min(latest effectiveDateEnd(), last finished month)` of the ticked proposals.
- **No commits.** Each task ends by staging its files (`git add`). The owner reviews every file before it enters history.
- Tests: one Pest run at a time (shared test DB). Run only the affected files, never the full suite. Run `vendor/bin/pint --dirty --format agent` after PHP edits.
- Commands use `.\php.cmd` (PHP 8.5), e.g. `.\php.cmd artisan test --compact tests/Feature/SpecialDonorReportTest.php`.

## Review Focus

1. **A proposal leaves Active (or loses its agreement) between ticking and Save.** Save refuses with `donor_reports.special.proposal_not_eligible` naming it, and nothing is written. Test in Task 4.
2. **Tampered ids** (another donor, another program, an invisible proposal) are refused on the server, not only greyed. Test in Task 3.
3. **The month range covers a gap between two grants, or misses one proposal entirely.** That block renders "no months in this range", other blocks still render, and Save still works. Test in Task 3.
4. **Every center of a ticked proposal is hidden.** Save is refused with `donor_reports.special.no_centers`. Test in Task 4.
5. **A special report with the same lead agreement and months as a regular report.** Both rows coexist as v1, and neither one's task is released. Test in Task 1.

---

### Task 1: Data — series, program and agreements pivot

**Files:**
- Create: `database/migrations/2026_12_09_100000_add_special_columns_to_donor_reports_table.php` (via `.\php.cmd artisan make:migration`)
- Modify: `app/Models/DonorReport.php`, `database/factories/DonorReportFactory.php`
- Modify: `app/Actions/DonorReports/SaveDonorReportSnapshot.php` (`insertNextVersion`), `app/Actions/Tasks/SyncReportTask.php:175-193`, `app/Support/Desk/DeskWork.php:175-180`, `resources/views/pages/donor-reports/⚡show.blade.php:82-97` (`versions()`)
- Test: `tests/Feature/SpecialDonorReportDataTest.php`

**Interfaces:**
- Produces:
  - columns `donor_reports.series` (string 36, default `''`) and `donor_reports.program_id` (nullable FK `programs`, nullOnDelete);
  - unique key `donor_reports_agreement_period_series_version_unique` on `(donor_proposal_id, type, period_start, period_end, series, version)`, replacing `donor_reports_agreement_period_version_unique`;
  - pivot `donor_proposal_donor_report` (`id`, `donor_report_id` FK cascade, `donor_proposal_id` FK restrict, `sort` unsigned tinyint, timestamps, unique pair).
- Produces on `DonorReport`:
  - `isSpecial(): bool` (`series !== ''`)
  - `program(): BelongsTo`
  - `agreements(): BelongsToMany` (DonorProposal, ordered by pivot `sort`)
  - factory state `special(?string $series = null)`

- [ ] **Step 1: Write the failing tests**
  - `test('a special report and a regular report of the same agreement and months are both version 1')`: create both through `SaveDonorReportSnapshot::insertNextVersion`, with `series` `''` and a UUID. Expect both `version === 1`.
  - `test('a special series adds versions only to itself')`: two inserts with the same series. Expect versions `1` and `2`.
  - `test('a special report does not release the regular report task')`: the regular report's task status is unchanged after the special save (`SyncReportTask`).
  - `test('agreements come back in pivot order')`: attach 3 agreements with sort `2,0,1`. `agreements->pluck('id')` follows sort.
  - `test('the desk keeps one row per series')`: `DeskWork::newestVersions` returns 2 rows for one regular and one special report on the same key.
- [ ] **Step 2: Run `.\php.cmd artisan test --compact tests/Feature/SpecialDonorReportDataTest.php`.** Expect FAIL (unknown column `series`).
- [ ] **Step 3: Implement.**
  - Migration: drop the old unique, add the columns, add the new unique and the pivot. Write `down()`.
  - Model: fillable, relations, `isSpecial()`.
  - Add `->where('series', $attributes['series'] ?? '')` to `insertNextVersion`, `versions()`, `newestVersions` (key gains `series`) and `releaseSuperseded`.
- [ ] **Step 4: Run Task 1 tests plus `tests/Feature/DonorReportBuilderTest.php tests/Feature/ReportTaskTest.php tests/Feature/Desk/DeskPanelDataTest.php`.** Expect PASS.
- [ ] **Step 5: Pint and stage.**

### Task 2: Aggregator restricted to chosen locations

**Files:**
- Modify: `app/Support/DonorReportAggregator.php:62` and the queries at `:82`, `:84`, `:168-184`
- Test: `tests/Feature/DonorReportAggregatorTest.php` (add a `describe('chosen locations')` block)

**Interfaces:**
- Produces: `aggregate(Proposal $proposal, CarbonImmutable $start, CarbonImmutable $end, bool $includeFinance, ?array $locationIds = null): array`. `null` means every location (today's behaviour). A list keeps only those `proposal_locations.id` in `centers`, targets, templates, narratives, files, activities and completeness.

- [ ] **Step 1: Write the failing tests.** Use helpers `donorReportProposal`, `donorReportRow`, `donorReportTarget`, `donorReportMonth` (two rows A and B with figures 10 and 5).
  - `test('only the chosen locations count')`: `aggregate(..., [A])`. Indicator `period.value === 10.0`. `centers` holds only A. Narratives and files carry only `project_id` A.
  - `test('null keeps every location')`: value `15.0`.
- [ ] **Step 2: Run the file.** Expect FAIL (too many arguments).
- [ ] **Step 3: Implement.** Filter `$centers` before `templateIdsByRow`. Add `->when($locationIds !== null, fn ($q) => $q->whereIn('proposal_location_id', $locationIds))` to the targets query. The query-count test (`:446`) must still pass.
- [ ] **Step 4: Run `tests/Feature/DonorReportAggregatorTest.php tests/Feature/FigureAgreementTest.php`.** Expect PASS.
- [ ] **Step 5: Pint and stage.**

### Task 3: Builder options and the special compose action

**Files:**
- Create: `app/Support/SpecialDonorReports.php` (`.\php.cmd artisan make:class Support/SpecialDonorReports`)
- Create: `app/Actions/DonorReports/ComposeSpecialDonorReport.php`
- Modify: `lang/en/donor_reports.php`, `lang/ar/donor_reports.php` (a `special` group)
- Test: `tests/Feature/SpecialDonorReportComposeTest.php`

**Interfaces:**
- Produces `App\Support\SpecialDonorReports` (final, static):
  - `programs(User $user): Collection<int, array{id: int, name: string, active: int}>`. Ordered by `Program::orderByName`. Keeps only programs with ≥1 Active visible proposal that has a location in it.
  - `proposals(User $user, int $programId): Collection<int, array{proposal: Proposal, blocked: ?string}>`. `blocked` is the lang key `special.blocked.no_agreement` or `special.blocked.no_grant_dates`, or null.
  - `window(Collection $proposals): ?array{start: string, end: string}` (`Y-m`, capped at last finished month; null when nothing finished)
  - `locationIds(Proposal $proposal, int $programId): list<int>`
  - `PARTS = ['indicators', 'narratives', 'files', 'finance']`
- Produces `ComposeSpecialDonorReport::handle(User $actor, int $programId, array $proposalIds, string $fromMonth, string $toMonth, array $settings): array`. Settings: `array{parts: list<string>, hidden_indicators: array<int, list<int>>, hidden_centers: array<int, list<int>>}`. It returns the v2 snapshot from the spec and throws `ValidationException` with keys:
  - `proposalIds`: `special.choose_proposal`, `special.proposal_not_eligible` (:name), `special.other_donor`
  - `fromMonth`: `special.months_outside`
  - `parts`: `special.choose_part`
- Activities stay with the Indicators part *(plan's call)*. Indicators off drops `indicators`, `historical` and `activities` from a block. Finance is dropped unless the actor holds `funding-agreements.view`.

- [ ] **Step 1: Write the failing tests.**
  - `programs`: only programs with an Active proposal; counts are right; an Approved-only program is absent.
  - `proposals`: a no-agreement proposal is blocked with `special.blocked.no_agreement`; a proposal with no dates gets `no_grant_dates`.
  - `window`: two grants 2026-01..2026-06 and 2026-03..2027-02, with "now" `travelTo('2026-12-09')`, return `['2026-01', '2026-11']`.
  - The compose test dataset of refusals (Review Focus 2):
    - another donor's id → `proposalIds` `special.other_donor`;
    - a proposal not in the program → `proposal_not_eligible`;
    - an invisible proposal → `proposal_not_eligible`;
    - `fromMonth` before the window → `months_outside`;
    - empty parts → `choose_part`.
  - `test('a range that misses one grant keeps that block empty')` (Review Focus 3): that block's `period.months` is empty and `completeness.has_validated_data === false`; the other block has figures.
  - `test('hidden indicators and centers are left out')`: hidden indicator id absent from `indicators`; hidden location absent from `centers`.
  - `test('finance only for money holders')`: MEAL has no `finance` key; Financial has one.
- [ ] **Step 2: Run the file.** Expect FAIL (class not found).
- [ ] **Step 3: Implement.**
  - Per proposal: `ComposeDonorReport::eligibleProposal()`, then `ComposeDonorReport::snapshot()`. Extend `snapshot()` with the same optional `?array $locationIds` and pass it to the aggregator.
  - Window per proposal is `[max(from, grant start), min(to, grant end)]`. When that is empty, build the block with `period.months = []` and no figures, without calling the aggregator.
  - Then strip the hidden rows and the parts that are off.
- [ ] **Step 4: Run the file.** Expect PASS.
- [ ] **Step 5: Pint and stage.**

### Task 4: Save, track and regenerate a special report

**Files:**
- Create: `app/Actions/DonorReports/SaveSpecialDonorReport.php`
- Modify: `app/Actions/DonorReports/RegenerateDonorReport.php`, `app/Policies/DonorReportPolicy.php:158-168`
- Test: `tests/Feature/SpecialDonorReportSaveTest.php`

**Interfaces:**
- Consumes `ComposeSpecialDonorReport::handle`, `SaveDonorReportSnapshot::insertNextVersion`, and `DonorReport::agreements()`.
- Produces `SaveSpecialDonorReport::handle(User $actor, array $input): DonorReport`.
  - `$input` keys: `programId`, `proposalIds`, `fromMonth`, `toMonth`, `settings`, `title`, `audience`, `dueOn`, `responsibleEmployeeId` (required here, unlike the regular builder), `notes`.
  - Writes:
    - `type = narrative`, `period_type = custom`, `series = Str::uuid()`, `program_id`;
    - `donor_proposal_id` = the first proposal's agreement;
    - pivot rows in tick order.
  - Default title: `special.default_title` (`:donor · special report · :period`).

- [ ] **Step 1: Write the failing tests.**
  - `test('saving writes one report for all proposals')`: one row; `agreements` count 2; `program_id` set; `snapshot.schema_version === 2`; a task exists for the responsible.
  - `test('a proposal that left Active is refused at save')` (Review Focus 1): set it Completed after compose and before save. Expect error `proposalIds` and `assertDatabaseCount('donor_reports', 0)`.
  - `test('all centers hidden is refused')` (Review Focus 4): expect `special.no_centers`.
  - `test('regenerate keeps the series and settings')`: v2 has the same series, `settings` and pivot set.
  - `test('regenerate needs view on every proposal')`: a user who can view only the lead gets 403.
- [ ] **Step 2: Run the file.** Expect FAIL.
- [ ] **Step 3: Implement.**
  - Save: inside `insertNextVersion`'s guard, re-run `ComposeSpecialDonorReport::handle`, so eligibility is checked under the lock.
  - Regenerate: branch on `isSpecial()`, read `program.id`, the `proposals[*].header.proposal_id`, `period` and `settings` from the old snapshot, and copy the pivot.
  - Policy `regenerate`: for a special report, require `view` on every proposal of `agreements`.
- [ ] **Step 4: Run Task 4 tests plus `tests/Feature/DonorReportBuilderTest.php tests/Feature/ReportTaskTest.php`.** Expect PASS.
- [ ] **Step 5: Pint and stage.**

### Task 5: Rendering a special report (show, print, CSV, Tracker)

**Files:**
- Create: `resources/views/components/donor-reports/special-snapshot.blade.php`
- Modify: `resources/views/pages/donor-reports/⚡show.blade.php` (header lists every proposal, uses special-snapshot when `schema_version === 2`), `resources/views/pages/donor-reports/_print.blade.php`, `app/Http/Controllers/DonorReportExportController.php`, `app/Support/Reporting/ActiveReports.php:196-237`
- Test: `tests/Feature/SpecialDonorReportPagesTest.php`

**Interfaces:**
- Produces `<x-donor-reports.special-snapshot :snapshot="array" :show-finance="bool" :print="bool" />`. It renders the cover (`data-special-cover`), then per block an about header (`data-special-block="{proposal_id}"`) and `<x-donor-reports.snapshot :snapshot="$block">`. Absent keys already skip their sections.
- Tracker donor row for a special report: `programId = program_id`, `context = trans_choice('donor_reports.special.proposals_count', n)` with the lead name when `n === 1`.

- [ ] **Step 1: Write the failing tests.**
  - Show page:
    - 2 `data-special-block` elements;
    - both proposal names in `data-report-owner`;
    - `data-snapshot-narratives` absent when the narratives part was off;
    - no `data-snapshot-finance` for MEAL.
  - Print: 200 and both blocks.
  - CSV:
    - a `Proposal` column, with rows for both proposals;
    - no money columns for MEAL.
  - Tracker: `?kind=donor&program={id}` lists the special report; a regular report still has `programId` null.
- [ ] **Step 2: Run the file.** Expect FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run Task 5 tests plus `tests/Feature/DonorReportPagesTest.php --filter="show|print|csv"` and `tests/Feature/ActiveReportsTest.php`.** Expect PASS.
- [ ] **Step 5: Pint and stage.**

### Task 6: The builder page

**Files:**
- Modify: `resources/views/pages/donor-reports/⚡compose.blade.php` (rewrite the class and template)
- Create partials in `resources/views/pages/donor-reports/`: `_builder-programs.blade.php`, `_builder-proposals.blade.php`, `_builder-months.blade.php`, `_builder-parts.blade.php`, `_builder-save.blade.php`, `_builder-preview.blade.php`
- Modify: `lang/en/donor_reports.php`, `lang/ar/donor_reports.php`
- Test: `tests/Feature/SpecialDonorReportBuilderPageTest.php`

**Interfaces:**
- Consumes `SpecialDonorReports::*`, `ComposeSpecialDonorReport::handle`, `SaveSpecialDonorReport::handle`, `<x-donor-reports.special-snapshot>`.
- Component state:
  - `#[Url(as: 'proposal')] string $proposalId` (prefill only)
  - `?int $programId`, `array $proposalIds`, `string $fromMonth`, `string $toMonth`
  - `array $parts` (default `['indicators', 'narratives', 'files']`), `array $hiddenIndicators`, `array $hiddenCenters`
  - `string $title`, `string $audience = 'donor'`, `string $dueOn`, `string $responsibleEmployeeId`, `string $notes`
- Actions:
  - `chooseProgram(int $id)`, `changeProgram()`
  - `toggleProposal(int $id)` (resets the months to the whole window)
  - `pickMonth(string $ym)` (first click is the anchor, second click sets the range)
  - `quickRange(string $key)` with `all|3|6|year`
  - `save()`
- Computed: `programs`, `proposalRows`, `window`, `preview` (try/catch `ValidationException`, so it returns `null` plus the errors), `partCounts`.
- data-test hooks:
  - `program-card-{id}`, `proposal-row-{id}`, `month-{Y-m}`, `quick-{key}`
  - `part-{name}`, `fold-indicators`, `fold-centers`
  - `save-special-report`, `special-empty-step`

- [ ] **Step 1: Write the failing tests** (Livewire::test with the MEAL Manager and Financial roles).
  - The page lists only programs with Active proposals; a program with none is disabled.
  - `chooseProgram`, then the rows are that program's Active proposals; a blocked row has `disabled` and its reason.
  - After ticking one proposal, another donor's row is disabled with `special.blocked.other_donor`.
  - `toggleProposal` sets `fromMonth`/`toMonth` to the window; a `month-2025-12` button before the grant is `disabled`; the running month is `disabled`.
  - `quickRange('3')` sets the last 3 finished months.
  - A part with nothing in range renders `part-files` disabled with `special.none.files`.
  - Finance switch is absent for MEAL and present for Financial.
  - `?proposal={id}` preselects its program and ticks it.
  - `save()` redirects to `donor-reports.show` and writes `series`.
  - The page needs `reports.aggregate` (403 otherwise).
- [ ] **Step 2: Run the file.** Expect FAIL.
- [ ] **Step 3: Implement**, following the mockup:
  - Left rail sticky on wide screens, stacked with a sticky Save bar under 980px.
  - Right side shows the empty step, the cover and the blocks.
  - `wire:model.live` on switches and fields; month buttons use `wire:click`.
  - Keep the page fast: cap the proposal list at 50 rows with search; compose once per request through `#[Computed]`.
- [ ] **Step 4: Run the file plus `tests/Feature/ActiveReportsTest.php tests/Feature/FundingAgreementTest.php tests/Feature/NavigationTest.php`.** Expect PASS.
- [ ] **Step 5: Look at the page in the user's running dev server** (`/donor-reports/compose`). Check it with one program, two proposals, a custom range, and the Arabic locale. Then run Pint and stage.

### Task 7: Old builder tests, rules, wrap-up

**Files:**
- Modify: `tests/Feature/DonorReportPagesTest.php` (the compose-page tests at :56, :61, :71, :97, :106, :115, :128, :144, :264, :295, :329, :371). They drive `proposalId` / `compose()` / `periodType`, which no longer exist. **Rewriting or removing them needs the owner's OK first.** Each still-valid behaviour (403, finance gating, completeness warning, no agreement, grant dates, back link, assignment-only MEAL) already has a twin in Task 6. Ask before touching this file.
- Rules: `record-rule` to replace the builder lines in `.ai/rules/donor-reports.md` and `.ai/rules/pages-donor-reports.md` with the special-builder facts (series, pivot, v2 snapshot, Active only, same donor, program locations).

- [ ] **Step 1: Ask the owner about the old compose-page tests.** Apply their answer.
- [ ] **Step 2: Run the affected files one at a time:** every test file from Tasks 1–6 plus `DonorReportPagesTest`, `DonorReportSubmissionTest`, `Desk/ReadyLayoutsTest`, `Notifications/DeadlineCatalogTest` and `Models/FactoryStateTest`. Expect all to PASS.
- [ ] **Step 3: Record the rules, run Pint, stage everything, and list for the owner** each changed file and the one command to run the full suite themselves: `.\php.cmd artisan test --compact`.
