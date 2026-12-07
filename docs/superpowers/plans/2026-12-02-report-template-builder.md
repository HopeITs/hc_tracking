# Report Template Builder Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the project-page "Monthly report template" tab with a standalone Report Template Builder (list, new-report wizard, template page, library of program templates) and make monthly reports carry everything Rami settled: beneficiaries table, extra fields, whole-report files, per-proposal quarter-end questions, MEAL section, main-filler-only send, combined-report exports.

**Architecture:** Builds on the existing template domain (`ReportTemplate`, lines, questions, placements, `ConfirmReportTemplate`, `JoinReportTemplate`, `ReportTemplatePrefiller`) — no parallel system. Templates are found by place and proposal only, never by project. Three stages, each shippable alone: (1) builder + library + roles, (2) monthly report content, (3) combined-report exports.

**Tech Stack:** Laravel, PHP 8.5 (`.\php.cmd`), Livewire 4 single-file pages (`pages::…`), Flux UI, Pest, MySQL.

**Spec:** the settled mockup https://claude.ai/artifact/1khKBSv4V3zUhLwPZGQDv4 (v6, 2026-12-02) and Rami's answer pages https://claude.ai/artifact/XmFgpMM9FS71Y3JvBxjR7W (rounds 1–2) and https://claude.ai/artifact/4FdzdTySreGyymPsCJa1xQ (round 3). Decisions are summarised in memory `report-template-builder-redesign.md`. User decisions 2026-12-02: the user owns monthly reports now; build without projects (do not wait for `wave4/Y-18-drop-projects`); change the site due-date setting; deliver in 3 stages.

## Global Constraints

- Only the MEAL Manager slot holder (`User::holdsMealManagerSlot()`) creates, places, confirms or edits templates and program templates. Everyone else fills their own part (R1, Q3, Q4).
- A shared indicator is one number from the center, counted in full for every proposal — never split by donor (O2).
- Templates are keyed by place (city × program × center or field work); they are never looked up through `project_id` (another developer removes projects).
- Edits reach monthly reports still in Draft only; Submitted and Validated reports never change (Q15). Retiring a line keeps it in the current month (Q23).
- Quarter-end questions are asked per proposal, every 3 months from that proposal's own start month: `actual_date_begin ?? planned_date_begin` (Q14, Q22).
- Notify on template confirm/change: center manager, every filler, program manager (`programs.manager_id`), governorate MEAL officer (`MealCoverage::responsibleForPlace`), public relations, MEAL Manager (Q7).
- Library is seen by MEAL officers, Public Relations (both roles), General Manager, MEAL Manager; edited by the MEAL Manager only (Q9).
- Program templates: several per program, chosen in the wizard; after an edit the MEAL Manager chooses "new templates only" or "new + running" (Q7 round 3, Q8).
- Beneficiaries rows: "Beneficiaries" = completed the full service (counted in the month they finish); "People reached this month" = received a service this month. Columns male, female, total (computed), of whom with a disability (in both rows, ≤ total). Optional age split; age groups belong to the program template; default `0–5, 6–12, 13–17, 18–24, 25–35, 36–59, 60+`.
- Monthly report due = 3 working days after month end, working week Sunday–Thursday (site setting).
- Combined reports: MEAL Manager, program manager, General Manager, Public Relations; exports Excel + PDF.
- Every string in `lang/en` and `lang/ar` (views-enums.md); Arabic plural ranges; RTL via `Locale::direction()`.
- Colours: `#be1f24` + greys only. Records are full pages; modals only for small confirmations (pages.md, views.md, ui.md).
- Migrations: plural tables with timestamps, singular alphabetical pivots with a unique pair, VARCHAR for labels, utf8mb4_unicode_ci (database-migrations.md, migrations.md). Models: `declare(strict_types=1)`, `#[Fillable]`, `casts()`, `CarbonImmutable` (models.md).
- Tests: Pest feature tests, run only the affected files with `.\php.cmd vendor/bin/pest <file>`; never the full suite. Run `.\php.cmd vendor/bin/pint --dirty --format agent` before each hand-back.
- Never commit without the user's OK: each task ends with files staged and a proposed commit message.

## Review Focus

1. A MEAL officer, center manager or program manager reaching a manage action by URL or Livewire call — expect 403, nothing written (owned by Task 1.2).
2. A proposal whose start month is not the template's first month sharing a report — expect quarter-end questions only for the proposals whose quarter ends that month (owned by Task 2.3).
3. A Submitted report when the template changes (line retired, question off, field removed, program template applied to running) — expect the report unchanged (owned by Tasks 1.7, 2.2).
4. "With a disability" larger than male + female, or blank rows on submit — expect a validation error and no submit (owned by Task 2.1).
5. A program template edited, then "new + running" chosen while a running template already has answers on a question being removed — expect the question switched off, answers kept, never deleted (owned by Task 1.8).

---

# Stage 1 — Builder, Library and roles

### Task 1.1: Decouple templates from projects

**Files:**
- Create: `app/Support/Reporting/TemplateDirectory.php`
- Modify: `app/Notifications/Recipients/ReportTemplateRecipients.php`, `app/Support/ReportTemplateQueue.php`, `resources/views/components/desk/panels/⚡templates.blade.php`, `app/Support/ReportTemplatePrefiller.php:570,658`
- Test: `tests/Feature/ReportTemplates/TemplateDirectoryTest.php`

**Interfaces:**
- Produces: `TemplateDirectory::visibleTo(User $user): Builder<ReportTemplate>`; `TemplateDirectory::fillersOf(ReportTemplate $t): Collection<User>` (Stage 1: location responsibles at the place; Task 1.6 adds stored fillers); `TemplateDirectory::notifiablesOf(ReportTemplate $t): Collection<User>` (the Q7 list, de-duplicated).
- Produces: route name `report-templates.show` with `{reportTemplate}` (id binding; templates have no slug) — used for every link that today goes to `projects.show?tab=template`.

- [ ] **Step 1: Write failing tests** — `visibleTo` returns: all templates for the MEAL Manager, General Manager and PR roles; covered places for a MEAL officer (`MealCoverage::covers`); the place's templates for a center manager who is a location responsible there; the program's templates for its `programs.manager_id`; none for a roleless user. `notifiablesOf` returns exactly the Q7 people for a template at `cu_a` with one extra filler, each once.
- [ ] **Step 2: Run** `.\php.cmd vendor/bin/pest tests/Feature/ReportTemplates/TemplateDirectoryTest.php` — expect FAIL (class missing).
- [ ] **Step 3: Implement `TemplateDirectory`** using `MealCoverage`, `MonthlyReportPreparers` and `programs.manager_id`; no `project_id` read anywhere.
- [ ] **Step 4: Repoint** `ReportTemplateRecipients` (stop extending `ProjectOwnedRecipients`; direct recipients = `notifiablesOf`), the queue rows, the desk panel and both prefiller notification subjects to `report-templates.show`.
- [ ] **Step 5: Run** the new test plus `ReportTemplateQueuePageTest.php`, `Desk/DeskPanelDataTest.php`, `Notifications/EventCatalogCoverageTest.php` — expect PASS.
- [ ] **Step 6: Stage** and propose commit "Find report templates by place, not project".

### Task 1.2: Permissions — MEAL Manager builds, others read their part

**Files:**
- Modify: `app/Policies/ReportTemplatePolicy.php`, `app/Policies/ReportTemplatePlacementPolicy.php`, `config/access-control.php:31-38,78,247-315`
- Create: `app/Policies/ProgramTemplatePolicy.php`
- Test: `tests/Feature/AccessControl/ReportTemplateBuilderAccessTest.php`

**Interfaces:**
- Produces abilities: `ReportTemplatePolicy::view|manage|comment|requestChange(User, ReportTemplate)`; `ProgramTemplatePolicy::viewAny|view|manage(User, ?ProgramTemplate)`.
- Permission names added: `report-templates.view` (MEAL, General Manager, Public Relations Manager, Public Relations, Managers), `report-templates.library` (MEAL, General Manager, Public Relations Manager, Public Relations). `report-templates.manage` stays MEAL-only but `manage` additionally requires `holdsMealManagerSlot()`.

- [ ] **Step 1: Write failing tests** (dataset per persona): MEAL Manager → manage true; MEAL officer covering the place → view true, manage false; center manager responsible at the place → view true, requestChange true, comment false; program manager of the program → view true, comment true; General Manager / PR → view true, library true, manage false; Team Member → view false.
- [ ] **Step 2: Run** the test — expect FAIL.
- [ ] **Step 3: Implement** the policies on top of `TemplateDirectory::visibleTo` and seed the two permissions in `RolesAndPermissionsSeeder` via `config/access-control.php`.
- [ ] **Step 4: Run** the test plus `AccessControl/RoleMatrixTest.php`, `AccessControlCatalogTest.php`, `AccessControl/PolicyCoverageTest.php` — expect PASS (update their expected matrices).
- [ ] **Step 5: Stage** and propose commit "Only the MEAL Manager builds report templates".

### Task 1.3: Templates list page (replaces "Templates to confirm")

**Files:**
- Modify: `resources/views/pages/report-templates/⚡index.blade.php` (+ `_index-*` partials), `routes/web.php:359`, `app/Support/Desk/Destinations.php:290`, `lang/{en,ar}/report_templates.php`, `lang/{en,ar}/navigation.php:28`
- Test: `tests/Feature/ReportTemplates/ReportTemplatesIndexTest.php`

**Interfaces:**
- Consumes: `TemplateDirectory::visibleTo`, `ReportTemplateQueue` (placements, pending, lines added).
- Produces: route `report-templates.index` gated by `report-templates.view`; nav label "Report templates" / "قوالب التقارير".

- [ ] **Step 1: Write failing tests**: MEAL Manager sees four stat buttons (waiting for a reporting choice, new to confirm, lines added, change requests) with counts; a MEAL officer sees only covered places and no stat buttons or "New report template"; search + governorate + program filters narrow the cards; group by proposal / governorate / center / program renders one heading per group; each card links to `report-templates.show`.
- [ ] **Step 2: Run** — expect FAIL.
- [ ] **Step 3: Implement** in `<x-desk.register>` (pages.md): next-step card, stat cards, placement rows (existing Join/Create modals stay until Task 1.5 replaces them), filter bar with `x-ui.header-filter-select`, card grid. Page ≤ 750 lines.
- [ ] **Step 4: Run** the test plus `ReportTemplateQueuePageTest.php`, `NavigationTest.php` — expect PASS.
- [ ] **Step 5: Stage** and propose commit "Report templates list replaces Templates to confirm".

### Task 1.4: Template page — Build tab (parity with the project tab)

**Files:**
- Create: `resources/views/pages/report-templates/⚡show.blade.php`, `_show-header.blade.php`, `_show-details.blade.php`, `_show-lines.blade.php`, `_show-questions.blade.php`, `_show-modals.blade.php`
- Create: `app/Livewire/Concerns/ReportTemplates/ManagesTemplateLines.php`, `ManagesTemplateQuestions.php` (moved from `app/Livewire/Concerns/Projects/ManagesReportTemplate.php`, minus every project lookup)
- Modify: `routes/web.php` (add `report-templates/{reportTemplate}` → `pages::report-templates.show`, `can:view,reportTemplate`)
- Test: `tests/Feature/ReportTemplates/ReportTemplateShowTest.php`

**Interfaces:**
- Consumes: existing actions `ConfirmReportTemplate`, `SaveReportTemplateLine`, `RetireReportTemplateLine`, `Save/Move/SetActive/DeleteReportTemplateQuestion` unchanged.
- Produces: page sections with ids `details`, `lines`, `questions` (Task 1.6/1.7 add `talk`, `fillers`; Stage 2 adds `beneficiaries`, `fields`, `files`).

- [ ] **Step 1: Write failing tests**: the MEAL Manager confirms selected pending lines (template becomes confirmed, `ReportTemplateConfirmed` dispatched), edits a line schedule, retires a line, adds/moves/switches off a question, cannot delete an answered question; any edit to a confirmed template sends new event `report_template.changed` once per save to `TemplateDirectory::notifiablesOf` (add to `EventCatalog` + `lang/{en,ar}/notifications.php`); a MEAL officer gets the page read-only (no edit controls, `confirmReportTemplate` call → 403); a user outside `visibleTo` gets 404/403 by URL.
- [ ] **Step 2: Run** — expect FAIL.
- [ ] **Step 3: Implement** header facts (governorate, program, program manager, location, fills the report, MEAL officer), read-only banner text, red pending banner, sticky "Confirm selected lines" bar, confirm modal listing `notifiablesOf`. Port the existing tab markup; keep per-line evidence editing as today (Stage 2 moves files to the whole report).
- [ ] **Step 4: Run** the test plus `ReportTemplatePageTest.php`, `ConfirmReportTemplateTest.php`, `ReportTemplateQuestionsTest.php` — expect PASS.
- [ ] **Step 5: Stage** and propose commit "Standalone report template page".

### Task 1.5: New report template wizard

**Files:**
- Create: `resources/views/pages/report-templates/⚡create.blade.php` (+ `_create-step-*.blade.php`)
- Create: `app/Actions/ReportTemplates/StartReportTemplate.php`
- Modify: `app/Support/ReportTemplatePrefiller.php` (accept a `?ProgramTemplate`), `app/Actions/ReportTemplates/JoinReportTemplate.php`, `CreateReportTemplateForProposal.php`
- Test: `tests/Feature/ReportTemplates/StartReportTemplateTest.php`, `tests/Feature/ReportTemplates/CreateWizardPageTest.php`

**Interfaces:**
- Produces: `StartReportTemplate::handle(Proposal $proposal, ReportPlace $place, ?ProgramTemplate $from, list<int> $planIndicatorIds): ReportTemplate` — free place only; throws `ValidationException` when the place already has a template (use Join/Create).
- Consumes: `JoinReportTemplate::handle(...)`, `CreateReportTemplateForProposal::handle(...)` gain an optional `?ProgramTemplate $from` used only to seed questions (and in Stage 2 fields/files/beneficiary settings).
- Routes: `report-templates.create` (`?proposal=&place=` pre-selects; placement rows link here at step 3).

- [ ] **Step 1: Write failing tests**: free place → template pending with the chosen lines pending and questions copied from the program template (or the whole active bank when none); occupied place → step 3 offers Join (shared indicators always added, extra ones as ticked) or Create separate; a placement row opens the wizard at step 3 and deciding it marks the placement joined/created; non-MEAL-Manager → 403.
- [ ] **Step 2: Run** — expect FAIL.
- [ ] **Step 3: Implement** 4 steps (proposal → place → new or existing → indicators + "Start from" program template radio, default the first program template of the program). Remove the old Join/Create modals from the list page.
- [ ] **Step 4: Run** the two new tests plus `JoinReportTemplateTest.php`, `CreateReportTemplateForProposalTest.php`, `ReportTemplatePlacementTest.php` — expect PASS.
- [ ] **Step 5: Stage** and propose commit "New report template wizard".

### Task 1.6: Fillers, change requests and comments

**Files:**
- Create migrations: `report_template_fillers` (report_template_id FK cascade, user_id FK cascade, is_main bool, unique pair), `report_template_change_requests` (report_template_id, requested_by user FK, body VARCHAR 1000, reason VARCHAR 1000, status, decided_by nullable, decided_at nullable, reply VARCHAR 1000 nullable), `report_template_comments` (report_template_id, user_id, body VARCHAR 1000)
- Create: `app/Models/ReportTemplateFiller.php`, `ReportTemplateChangeRequest.php`, `ReportTemplateComment.php`, `app/Enums/TemplateChangeRequestStatus.php` (`Open='open'`, `Done='done'`, `Declined='declined'`)
- Create actions: `SaveReportTemplateFillers::handle(ReportTemplate, int $mainUserId, list<int> $otherUserIds)`, `RequestReportTemplateChange::handle(ReportTemplate, User, string $body, string $reason)`, `DecideReportTemplateChange::handle(ReportTemplateChangeRequest, User, TemplateChangeRequestStatus $decision, ?string $reply)` (reply required when Declined), `CommentOnReportTemplate::handle(ReportTemplate, User, string $body)`
- Create: `_show-talk.blade.php`, `_show-fillers.blade.php`; events `report_template.change_requested`, `report_template.change_decided`, `report_template.commented` in `EventCatalog` + `lang/{en,ar}/notifications.php`
- Test: `tests/Feature/ReportTemplates/TemplateTalkTest.php`, `tests/Feature/ReportTemplates/TemplateFillersTest.php`

**Interfaces:**
- Produces: `ReportTemplate::fillers()` HasMany; `ReportTemplate::mainFiller(): ?User`; `TemplateDirectory::fillersOf` now returns stored fillers (main first), falling back to location responsibles when none stored. Field-work templates (`center_id` null, `city_wide`) cannot be confirmed without a main filler.

- [ ] **Step 1: Write failing tests**: center manager sends a request (reason required) → MEAL Manager notified; MEAL Manager marks done or declines (reply required) → requester notified; program manager comments → MEAL Manager notified; MEAL officer cannot request or comment; MEAL Manager adds a second filler → both notified on the next confirm; confirming a field-work template with no main filler is refused with "Choose who fills this report first."
- [ ] **Step 2: Run** — expect FAIL.
- [ ] **Step 3: Implement** models (morph keys in `AppServiceProvider::configureMorphMap` + `MorphMapTest`), actions, sections; default main filler on prefill = the place's location responsible.
- [ ] **Step 4: Run** both tests plus `Models/MorphMapTest.php`, `Notifications/EventCatalogCoverageTest.php` — expect PASS.
- [ ] **Step 5: Stage** and propose commit "Template fillers, change requests and comments".

### Task 1.7: Preview, Calendar and History tabs

**Files:**
- Create: `_show-preview.blade.php`, `_show-calendar.blade.php`, `_show-history.blade.php`, `app/Support/Reporting/QuarterEnds.php`
- Test: `tests/Unit/QuarterEndsTest.php`, extend `ReportTemplateShowTest.php`

**Interfaces:**
- Produces: `QuarterEnds::startOf(Proposal $p): CarbonImmutable` (first of month of `actual_date_begin ?? planned_date_begin`); `QuarterEnds::endsIn(Proposal $p, CarbonImmutable $month): bool` (`month ≥ start` and `(monthsBetween) % 3 === 2`); `QuarterEnds::proposalsEndingIn(ReportTemplate $t, CarbonImmutable $month): Collection<int, Proposal>`.

- [ ] **Step 1: Write failing tests**: `endsIn` for a Jan start → Mar, Jun, Sep, Dec true, Apr false; for a Nov start → Jan, Apr true; before start false. Preview for Dec 2026 on a template shared by a Jan-start and a Nov-start proposal shows one quarter-end block (Jan-start) and the Nov-start one in Jan 2027. Calendar marks: confirmed line due (solid), pending line (ring), retired line in its past months (grey ring); legend text present. History lists `RecordsActivity` entries newest first.
- [ ] **Step 2: Run** — expect FAIL.
- [ ] **Step 3: Implement** `QuarterEnds` and the three tabs (preview is read-only; month select over the template window; due date from `MonthlyReportPeriods::dueDate`).
- [ ] **Step 4: Run** both tests — expect PASS.
- [ ] **Step 5: Stage** and propose commit "Template preview, calendar and history".

### Task 1.8: Library — program templates and question bank

**Files:**
- Create migrations: `program_templates` (program_id FK restrict, name VARCHAR 150, has_unapplied_changes bool default false), `library_indicator_program_template` (library_indicator_id, program_template_id, entered_by, unique pair), `narrative_question_program_template` (narrative_question_id, program_template_id, sort_order, unique pair); add `report_templates.program_template_id` nullable FK nullOnDelete; data migration seeding one "<Program> – standard" template per active program from its program framework indicators and all active bank questions
- Create: `app/Models/ProgramTemplate.php`, actions `app/Actions/ProgramTemplates/SaveProgramTemplate.php`, `DuplicateProgramTemplate.php`, `ApplyProgramTemplate.php`
- Create pages: `resources/views/pages/report-templates/library/⚡index.blade.php` (tabs Program templates | Question bank), `library/⚡show.blade.php`
- Modify: `routes/web.php` (`report-templates.library.index`, `report-templates.library.show` gated by `report-templates.library`; `admin/narrative-questions` redirects to `report-templates.library.index?tab=bank`), `Destinations.php` (Library entry under monitoring_evaluation)
- Test: `tests/Feature/ProgramTemplates/ProgramTemplatesTest.php`, `tests/Feature/ProgramTemplates/ApplyProgramTemplateTest.php`

**Interfaces:**
- Produces: `ApplyProgramTemplate::handle(ProgramTemplate $pt, bool $toRunning): int` (returns templates touched; clears `has_unapplied_changes`). With `$toRunning`: for every template with `program_template_id = $pt->id`, add missing bank questions as copies, switch off (never delete) bank-linked questions no longer chosen; record activity; notify `notifiablesOf`. Stage 2 extends it to fields, files, beneficiary settings.
- Produces: `ProgramTemplate::indicators()` BelongsToMany `LibraryIndicator` with pivot `entered_by`, `questions()` BelongsToMany `NarrativeQuestion` ordered by pivot `sort_order`.

- [ ] **Step 1: Write failing tests**: MEAL Manager creates, renames, duplicates a program template; ticking an indicator/question sets `has_unapplied_changes`; apply "new only" touches 0 templates; apply "new + running" adds a newly chosen question to two running templates and switches off a removed one that has answers (answers kept); MEAL officer / GM / PR see the library read-only; program manager and center manager get 403; the question bank tab reuses the existing NarrativeQuestions actions.
- [ ] **Step 2: Run** — expect FAIL.
- [ ] **Step 3: Implement** models, actions, pages (sticky "Apply the changes to: New report templates only | New ones and the N running" bar), wizard "Start from" options (Task 1.5) now list `ProgramTemplate::where('program_id', …)`.
- [ ] **Step 4: Run** both tests plus `NarrativeQuestionsTest.php`, `StartReportTemplateTest.php` — expect PASS.
- [ ] **Step 5: Stage** and propose commit "Library of program templates and the question bank".

### Task 1.9: Remove the project-page template tab

**Files:**
- Delete: `resources/views/pages/projects/_show-template-tab.blade.php`, `_show-template-questions.blade.php`, `_show-template-modals.blade.php`, `app/Livewire/Concerns/Projects/ManagesReportTemplate.php`
- Modify: `resources/views/pages/projects/⚡show.blade.php:45,302,311` (drop the trait and tab; `?tab=template` redirects to `report-templates.show` of the location's template)
- Test: update `tests/Feature/ReportTemplatePageTest.php`, `tests/PHPStan/ProjectsShowPageHost.php`

- [ ] **Step 1: Write the failing test**: `projects.show?tab=template` on a location with a template redirects to `report-templates.show`.
- [ ] **Step 2: Run** — expect FAIL.
- [ ] **Step 3: Remove** the tab and trait; add the redirect.
- [ ] **Step 4: Run** `ReportTemplatePageTest.php`, `ProgramDetailTest.php`, `NavigationTest.php`, and `.\php.cmd vendor/bin/phpstan analyse --memory-limit=1G` on touched paths — expect PASS.
- [ ] **Step 5: Stage** and propose commit "Template tab leaves the project page". **Ask the user before deleting files** (another developer is removing projects — confirm no overlap with `wave4/Y-18-drop-projects`).

---

# Stage 2 — Monthly report content

### Task 2.1: Beneficiaries table

**Files:**
- Migrations: `report_templates` + `program_templates` add `tracks_people_reached` bool default true, `splits_by_age` bool default false, `age_groups` json nullable; `monthly_report_beneficiaries` (monthly_report_id FK cascade, kind, age_group VARCHAR 20 nullable, male, female, with_disability unsigned int, unique (monthly_report_id, kind, age_group))
- Create: `app/Enums/BeneficiaryKind.php` (`Completed='completed'`, `Reached='reached'`), `app/Models/MonthlyReportBeneficiary.php`, `app/Actions/MonthlyReports/SaveMonthlyReportBeneficiaries.php`
- Create views: `resources/views/components/monthly-reports/beneficiaries-table.blade.php`, builder section `_show-beneficiaries.blade.php`, library section
- Modify: `SubmitMonthlyReport.php` (require every row), `lang/{en,ar}/monthly_reports.php`
- Test: `tests/Feature/MonthlyReports/BeneficiariesTableTest.php`

**Interfaces:**
- Produces: `SaveMonthlyReportBeneficiaries::handle(MonthlyReport $r, User $by, list<array{kind:string,age_group:?string,male:int,female:int,with_disability:int}> $rows): void`; age groups are snapshotted from the template at first save.

- [ ] Steps: failing tests (rows saved; total = male + female shown; with_disability > total → error "People with a disability can’t be more than the total of their row."; people-reached row absent when off; age split rows per group with a total row; submit refused while rows are blank; Submitted report read-only) → run (FAIL) → implement (row help texts are Rami's definitions; banner with his 50 → 48 → 45 example) → run (PASS) → stage + propose commit.

### Task 2.2: Extra fields

**Files:**
- Migrations: `program_template_fields` and `report_template_fields` (label_en, label_ar VARCHAR 150, type, options json nullable, is_required, frequency, sort_order; report fields add `source_field_id` nullable, `removed_from` date nullable); `monthly_report_field_values` (monthly_report_id, report_template_field_id nullOnDelete, proposal_id nullable, label snapshot VARCHAR 150, value VARCHAR 2000, unique (report, field, proposal))
- Create: `app/Enums/ExtraFieldType.php` (`Number`, `ShortText`, `LongText`, `Date`, `YesNo`, `Choice`), models, actions `SaveReportTemplateField`, `MoveReportTemplateField`, `RemoveReportTemplateField` (sets `removed_from` on confirmed templates), `SaveMonthlyReportFieldValues`
- Modify: `ApplyProgramTemplate` (fields by `source_field_id`), `StartReportTemplate`/Join/Create (copy fields)
- Test: `tests/Feature/ReportTemplates/ExtraFieldsTest.php`

- [ ] Steps: failing tests (MEAL Manager adds a choice field with ≥ 2 options; required field blocks submit; removed field disappears from drafts only; quarter-end field asked once per proposal ending its quarter) → run → implement → run → stage + propose commit.

### Task 2.3: Narrative questions per proposal and the MEAL section

**Files:**
- Migrations: `narrative_questions` and `report_template_questions` add `answered_by` (default `center`); `monthly_report_answers` add `proposal_id` nullable + unique (report, question, proposal); data migration adding bank questions "Activities implemented this month" (center) and "Accountability and feedback" (meal) via the shared `DefaultNarrativeQuestions::ensure()`
- Create: `app/Enums/QuestionResponder.php` (`Center='center'`, `Meal='meal'`)
- Modify: `ReportTemplateQuestion::askedIn` → `ReportTemplateQuestion::askedFor(CarbonImmutable $month): Collection<int, ?Proposal>` using `QuarterEnds::proposalsEndingIn` (monthly questions return `[null]`), `SaveMonthlyReportAnswers` (center answers while Draft by preparers; meal answers while Submitted by the validator), `_show-answers.blade.php`
- Test: `tests/Feature/MonthlyReports/QuarterEndPerProposalTest.php`, `tests/Feature/MonthlyReports/MealSectionTest.php`

- [ ] Steps: failing tests (Dec report on a Jan-start + Nov-start shared template asks quarter-end questions once, for the Jan-start proposal; Jan report asks them for the Nov-start one; validator writes "Accountability and feedback" after submit, preparer cannot; validate refused while a meal answer is empty) → run → implement → run (also `MonthlyReportAnswersAndFilesTest.php`) → stage + propose commit.

### Task 2.4: Whole-report supporting files

**Files:**
- Migrations: `evidence_type_report_template` and `evidence_type_program_template` pivots; data migration filling each template's set with the union of its lines' evidence types; stop reading `report_template_line_evidence_types` (keep the table)
- Modify: `SubmitMonthlyReport::ensureEvidence` (each required type ≥ 1 file and ≥ 1 file overall, files with no line/entry), `ManagesMonthlyReportFiles::openFileModal` (allow report-level files), builder `_show-files.blade.php`, remove evidence from the line editor
- Test: `tests/Feature/MonthlyReports/ReportFilesTest.php`

- [ ] Steps: failing tests (report-level upload; submit refused until each required type has a file; activity-entry evidence rule unchanged) → run → implement → run (also `MonthlyReportAnswersAndFilesTest.php`) → stage + propose commit.

### Task 2.5: Main filler sends; helpers fill

**Files:**
- Modify: `app/Support/MonthlyReportPreparers.php` (add stored fillers), `app/Policies/MonthlyReportPolicy.php` (`submit` only for `ReportTemplate::mainFiller()`; other preparers keep fill abilities), `_show-actionbar.blade.php` (note "Only {name} (center manager) presses Send.")
- Test: `tests/Feature/MonthlyReports/MainFillerSubmitTest.php`

- [ ] Steps: failing tests (helper saves lines but submit → 403; main filler submits) → run → implement → run (also `AccessControl/MonthlyReportAuthorizationTest.php`, `MonthlyReportWorkflowTest.php`) → stage + propose commit.

### Task 2.6: Due date — 3 working days, Sunday to Thursday

**Files:**
- Modify: `config/notifications.php:188,206` (`working_days => [7, 1, 2, 3, 4]`, `monthly_report_due_working_days => 3`); data migration updating stored admin settings that still hold the old defaults
- Test: extend `tests/Feature/MonthlyReportReturnDeadlineTest.php`

- [ ] Steps: failing test (Dec 2026 report due 5 Jan 2027; a stored custom value is left untouched) → run → implement → run → stage + propose commit. **Tell the user this moves every deadline and alert that uses the working week.**

---

# Stage 3 — Combined reports

### Task 3.0: Choose export packages (needs user approval)

Excel and PDF need a dependency (CLAUDE.md: no dependency change without approval). Ask the user to approve one of: `openspout/openspout` (Excel) and `barryvdh/laravel-dompdf` (PDF, Arabic needs an embedded Somar font). Stop until approved.

### Task 3.1: Access and beneficiaries totals

**Files:**
- Modify: `routes/web.php:281` gate (`reports.aggregate` or a new `reports.combined` for MEAL, Managers-as-program-manager, General Manager, PR roles), `BuildsMonthlyMatrix`, `ReportExtraction` (only via `ReportExtraction::for(ExtractionFilter)` — reporting.md)
- Test: `tests/Feature/MonthlyMatrixFiltersTest.php`, new `tests/Feature/Reports/CombinedBeneficiariesTest.php`

- [ ] Steps: failing tests (program manager limited to own program; beneficiaries and people-reached totals per group from validated reports; ratios stay pooled Σnumerator ÷ Σdenominator — this already weights by beneficiaries, matching Q17) → run → implement → run → stage + propose commit.

### Task 3.2: Excel and PDF export

**Files:**
- Create: `app/Support/Reporting/MatrixExcelExport.php`, `MatrixPdfExport.php`; modify `ExportsMonthlyMatrix` (keep CSV, add `exportExcel`, `exportPdf`, same rate limit)
- Test: `tests/Feature/Reports/MatrixExportsTest.php`

- [ ] Steps: failing tests (both downloads return the filtered rows, Arabic headers in `ar`, 10/min limit) → run → implement → run → stage + propose commit.

---

## Open points to confirm while executing

- Task 1.9 deletes project-page files: confirm with the developer of `wave4/Y-18-drop-projects` first.
- Task 2.6 changes the working week for all alerts site-wide.
- Task 3.0 needs dependency approval.
- Rami's "weighted average by beneficiaries" (Q17) is met by the existing pooled ratio; tell him so when Stage 3 ships.
