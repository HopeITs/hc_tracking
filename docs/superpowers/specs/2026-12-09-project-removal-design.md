# Projects removed: a center is a place inside its proposal — design

Date: 2026-12-09 · Branch: `project-removal` · Status: **all decisions in; waiting for the user's approval** (builder check done, its questions answered below)

## 1. Intent

The user's words: *"remove projects and projects show and all its connections
completely … the project should become physical center only and everything
else should be in proposal."*

Y-18 (merged into `main`) already removed the `projects` tables and the
`Project` model. What is left is the **"project" as a screen and as a
lifecycle** that lives on the location row (`proposal_locations`: proposal ×
city × program, with its HR centers). This work removes that screen and that
lifecycle. Afterwards, a center is only a **place inside its proposal**. Its
work (tasks, files, risks, targets, reports) is seen and managed on the
proposal page.

## 2. Where we start (measured 2026-12-09, local `hc_tracking`)

- **Database:** no legacy project tables are left. There are 47 location rows,
  with 32 tasks, 12 files and 25 risks sitting on them. All 47 rows have
  sectors. 202 `activities` rows carry `project.*` events. `project_redirects`
  holds 0 rows.
- **The row's own lifecycle:**
  - `status` uses `ProjectStatus`: draft, submitted, approved, active, closed, archived.
  - It also has `start_date`, `end_date`, `description` and `slug`.
  - On 38 of the 47 rows, the dates differ from the proposal's dates.
  - 2 rows are `closed` while their proposal is approved.
  - 2 rows are `active` while their proposal is rejected.
- **Screens:**
  - Routes: `projects.index`, `projects.show` and `projects.files.download`.
  - Code: 20 views under `pages/projects` and 11 traits in
    `app/Livewire/Concerns/Projects` (about 4,900 lines).
  - Links: 46 links to `projects.show`, spread over 37 files.
  - Desk: the `projects` and `flow` cards, Glance's "running" figure, and
    the Ask, Shortcuts and Destinations entries.
- **Names:**
  - `ProjectStatus` appears in 50 files.
  - There are 21 `project.*` events and the permissions `projects.view`,
    `projects.create`, `projects.update` and `projects.delete`.
  - `lang/{en,ar}/projects.php` has 283 lines each.
  - There is a `project_activity_statuses` table with its model.
  - Classes: `ProjectPace`, `ProjectStage`, `ProjectDatesScanner`,
    `ProjectRecipients`, `ProjectRedirects`, `ProjectFileDownloadController`,
    `BuildsProjectGantt` and `RealProjectsSeeder`.
  - Components: `ui/project-funding-badge`, `ui/project-number` and
    `components/projects/*`.
- **Tests:** 79 files name the project pages or project classes.

What the proposal page offers today:
- **On its own page it has no tabs** (builder check, confirmed). It shows a
  proposal card with "See more", then the folded sections of "More about this
  proposal" (`FoldsProposalSections`): money, coming up, plan, reports, docs
  and history.
- A "Projects & places" section was removed there on 2026-11-23 (PR
  feedback), because the project page existed then.
- The tab strip (Projects, Targets, Reports, Documents …) renders only
  `$embedded`, and the only page that embeds it is the project page this work
  deletes. That embedded mode therefore goes too.
- The docs section already lists the rows' files, read-only.
- Accepting or declining a place's responsible already works from the
  proposal (commit `454e4ca9`).
- **HR centers on rows.** A row holds its HR centers in
  `proposal_location_centers` (D-90), or none (field work, or "centre not set",
  D-82). Locally all 47 rows are "centre not set": 0 center links and 0
  field-work rows.

## 3. Decisions (user, 2026-12-09)

1. **Place only (option A).** A center has no lifecycle of its own.
2. **Dates.** A center keeps two optional dates, **joined on** and **stopped on**,
   plus a reason when it stops. An empty date means the proposal's date. There
   are no draft, active, closed or archived states for a center.
3. **The Projects directory and its Desk cards are deleted.** Revised
   2026-12-10 by the user: a **Centers** page in the sidebar replaces the
   directory, with full CRUD.
   - It lists every physical center the user may see, with filters. Clicking
     one opens its card on its proposal (still no page of its own).
   - Create, edit and delete go through the proposal form's own path
     (`SaveCenter` / `DeleteCenter`). On a proposal the donor approved, a
     change is a change request.
   - A center of an approved proposal is never deleted; it is stopped.
4. **Access to manage centers.** A new right, `proposals.manage-centers`,
   replaces `projects.update` and `projects.delete`. It goes to the roles that
   hold those today, Managers and the General Manager. A center's responsible
   keeps working on their own center.
5. **Description and sectors.** The center's description is dropped (the
   proposal has its own). Sectors stay on the center and are picked on the
   proposal page.
6. **Placement.** Centers get a new folded **Centers** section in "More about
   this proposal". This deliberately reverses the 2026-11-23 removal, now that
   the project page is gone.
7. **Dates per HR center.**
   - Each physical HR center of a row has its own joined/stopped dates.
   - A row keeps running while any of its centers runs.
   - A row with no HR center (field work, or centre not set) keeps the dates
     on the row itself.
8. **Nothing that only existed on the project page moves.** All four are
   dropped:
   - **Adding, editing or deleting a center's files.** The 12 existing files
     stay listed read-only in the docs section; new files go on the proposal.
   - **Scoping a program indicator to a center.** `ScopeIndicatorToLocation`
     is deleted; indicators already scoped keep their place.
   - **The center's history in the proposal.** Events are still recorded, and
     the activity log still shows them.
   - **The risk-awareness panel.**
9. **Visibility.**
   - Team Member, Media Team, MEAL and Managers can open **running**
     (approved or active) proposals, which is the delivery side they see
     today.
   - Drafts and the fundraising pipeline stay with PR, Finance and the GM.
   - Money stays behind its own permissions.
   - Today's reviewer and responsible access is unchanged.

Also settled in the conversation, as the designer's calls (the user did not object):

- The center's **beneficiary numbers stay**. They are entered per center in the
  proposal form, they are required to submit, and they are the base for
  percentage targets.
- The **working week stays** (`schedule_weekend` and `working_days`). It
  decides the center's monthly-report due dates, and it is a property of the
  physical center.
- The responsible still **accepts or declines** their center. A declined center
  stays blocked, as today.
- **Old `/projects/{slug}` links keep working** with a 301 to the proposal.
- **History stays.** The 202 activities are kept and relabelled.
- **No "project" word is left in the code** apart from migrations already
  merged and the redirect path. In code a center is a "location", in the UI it
  is a "center" (مركز).

## 4. Designer's calls from the builder check (they keep today's behaviour; the user may correct them)

- **Program managers keep their rights.** `User::ownedLocationIds()` already
  gives a program's manager edit and close rights on that program's centers.
  They keep both edit and stop.
- **The "running" gates stay, read from the data.** No status is stored.
  - Today a row counts as running only after its responsible accepts and
    MEAL confirms its report template (`ConfirmReportTemplate` →
    `ActivateLocation`).
  - The new rule keeps both gates: the acceptance comes from the assignment,
    the confirmation from the template.
  - `PrefillActiveReportTemplates`, `DataGapScanner` and `TracksProgramHealth`
    keep their counts.
- **The proposal's start and end use the same order as monthly reports**
  (`MonthlyReportGenerator::windowOf`):
  - start = `actual_date_begin`, else `planned_date_begin`;
  - end = `extended_date_end`, else `actual_date_end`, else `planned_date_end`.
- **The stop date of the 2 rows closed today.** `CloseLocation` kept the
  planned end and recorded no close date. They get:
  - the date of their close event, if one was recorded;
  - otherwise the date the row was last changed (`updated_at`).
  
  The migration prints the list so it can be checked.

## 5. Goals, non-goals, anti-goals

**Goals**
- No `projects.index`, `projects.show` or project file route, and no link to them.
- The proposal page's new **Centers** section is the one place a center is
  seen and managed.
- A center's period has one rule everywhere. It is held per HR center, or on
  the row when the row has no HR center:
  - It starts on `joined on`, or on the proposal's start when that is empty.
  - It ends on `stopped on`, or on the proposal's end when that is empty.
  - A row's period runs from its earliest center start to its latest center
    end.
  - Monthly reports of an HR center are due only inside that center's period.
  - A center counts as "running" only inside its period, only while its
    proposal runs, and only once both gates are passed (section 4).
- Everything named Project or `project.*` in `app/`, `resources/`, `lang/`,
  `config/`, `database/factories`, `database/seeders` and `tests/` is renamed
  or deleted.

**Non-goals**
- Moving a stopped center's unreached targets to other centers (Y-19
  reallocation). A stopped center's targets stay as they are.
- Renaming the `ProposalLocation` model or the `proposal_locations` table.
- Changing the proposal's own lifecycle, numbering, money or approval.
- Deleting the old backfill tools that migrations already merged still call
  (`app/Support/Locations/*Backfill`, the `*Backfill*` commands). Editing merged
  migrations is off limits.
- Bringing back the project page's own features (decision 8): editing a
  center's files, scoping an indicator to a center, showing a center's history
  on the proposal, the risk-awareness panel.
- A tab strip on the proposal's own page. The embedded mode of
  `proposals.show` is removed with its only host.

**Anti-goals** (a failure even if it works)
- Any task, file, risk, target, report, sector link or history entry is lost.
- Money becomes visible to someone who cannot see it today.
- A center gets a page, modal or side sheet of its own again.
- The word "project" or "مشروع" still shows in the UI.
- A proposal page gets slower: query counts stay flat as centers grow.

## 6. The design

### 6.1 Data (migrations, explicit index and FK names)

| Table · column | After |
|---|---|
| `proposal_locations.status` | dropped, after the data step below |
| `proposal_locations.start_date`, `end_date` | become `joined_on` and `stopped_on`, both nullable dates. Used only by a row with **no** HR center. |
| new `proposal_locations.stopped_reason` | varchar(500), nullable, same use |
| new `proposal_location_centers.joined_on`, `stopped_on`, `stopped_reason` | the same three, per physical HR center |
| `proposal_locations.description` | dropped |
| `proposal_locations.slug` | dropped, after the redirect table is filled |
| `city_id`, `program_id`, centers, `city_wide`, `is_new`, `responsible_employee_id`, `target_*`, `schedule_weekend`, `working_days`, `sort` | kept |

The data step runs once, before any column is dropped:

- **`joined_on`** = the row's `start_date`, but only when it is later than the
  proposal's start (section 4). Otherwise it is null.
- **`stopped_on`** is set only for rows that are `closed` or `archived`, using
  the date rule in section 4. Otherwise it is null.
- **`stopped_reason`** is left null for migrated rows.
- A planned end on a running row is **not** kept, because the proposal's end
  governs now.
- **Rows with HR centers.** Their values are copied onto each of their
  centers, and the row's own dates are then left null. Locally there are no
  such rows, so the per-center columns start empty.

The migration prints how many rows and centers got each date, and lists the
stopped ones.

The remaining data changes:

- **Old links.** A `location_redirects` table (`slug` unique,
  `proposal_location_id` FK with cascade on delete) is filled from the current
  slugs before `slug` is dropped. It replaces `project_redirects`, which is
  dropped.
- **Activity table.** `project_activity_statuses` is renamed to
  `location_activity_statuses`, and its model `ProjectActivityStatus` to
  `LocationActivityStatus`.
- **Event keys.**
  - Stored `project.*` event keys are rewritten to `location.*` in
    `activities`, `notifications` and stored notification settings.
  - Events that no longer happen keep a label for history only.
  - Every `down()` works on the data.

### 6.2 A center's period and state (one place in code)

One support class (or model methods) answers these questions, for a row and
for each of its HR centers:
- `periodStart()`, `periodEnd()`: the dates of section 5.
- `isWaitingForResponsible()`: the responsible has not accepted yet. This is
  read from the assignment.
- `isWaitingForTemplate()`: MEAL has not confirmed the report template at
  this place yet.
- `isRunning(today)`, which needs all of these:
  - the proposal is approved or active;
  - both gates are passed;
  - today falls inside the period;
  - the responsible has not declined;
  - the HR center is not inactive ("paused", as today).
- `hasStopped()`.

A matching query scope does the same in SQL, and one test pins that PHP and SQL
agree. Edit rights stay as today: `proposals.manage-centers`, the center's
responsible, and the program's manager (`User::ownedLocationIds()`).

About 34 files read `ProjectStatus` outside the project pages, for example:
- `ReportTemplateQueue`, `ConfirmReportTemplate`, `PrefillActiveReportTemplates`
- `DeskWork`, `DataGapScanner`, `MonthlyDigestScanner`, `TracksProgramHealth`
- `BuildsPortfolioGantt`, `RespondsToPlaceAssignments`, `EditsProposalLocations`
- `TransitionProposal`, `ApproveProposal`, `MaterialiseProposalLocations`

All of them move to this rule. Notes:
- "Paused" stays as it is: an inactive HR center.
- `MonthlyReportPeriods` uses the period.

Deleted, because a center no longer has these states:
- the actions `ActivateLocation`, `CloseLocation`, `ArchiveLocation`,
  `RestoreLocation`, `ReopenLocationAsDraft` and `ApproveLocationFromProposal`;
- `LocationPeriods::widen`;
- the `ProjectStatus` enum.

Stopping becomes one new action, `StopLocation`, open to
`proposals.manage-centers` holders and the program's manager:
- It stops **one HR center**, or a row that has no HR center.
- It takes the date and the reason, and records `location.stopped`.
- A row with several centers keeps running while any of its centers runs.
- Clearing the date un-stops the center.
- Setting `joined_on` goes through the same edit action as sectors and the
  working week.

`ConfirmReportTemplate` no longer calls an activate step. The template gate is
read from the confirmation itself.

### 6.3 The proposal page: the Centers section

The proposal page gets a new folded **Centers** section in "More about this
proposal" (`FoldsProposalSections`), placed before plan and reports. Old
`?tab=projects`, `?ptab=projects` and `#center-{id}` links open it with that
center in view.

It follows the house style: cards and folds, red and greys only, calm, and
nothing shown unless it helps. The section's one-line summary when folded is
"3 centers · 1 stopped".

```
▾ Centers · 3 centers · 1 stopped                [+ Add a center → proposal form]

┌ Homs · Education ───────────────────────────────────────────── Running ┐
│ Responsible: <employee> · accepted                                     │
│ 120 beneficiaries (40 m · 50 w · 15 b · 15 g) · Sun–Thu · Education    │
│   Al-Waer center ······ joined 5 Mar 2026 ············ running  [Stop] │
│   Al-Inshaat center ··· stopped 1 Jun 2026 · "Closed by HR"            │
│ Tasks 4 open / 9 · Files 3 · Risks 2 · Targets 12 · Reports 6          │
│ ▸ Tasks (fold, as today's list)                                [Edit]  │
└────────────────────────────────────────────────────────────────────────┘
┌ Aleppo · Health · Field work ───────────── Waiting for MEAL's template ┐
│ …                                                                      │
└────────────────────────────────────────────────────────────────────────┘
```

- **One card per row** (city · program). Its HR centers are lines inside the
  card, each with its own dates and its own Stop. A row with no HR center
  carries its dates and Stop on the card.
- **Card state.** One word: running, waiting for the responsible, waiting for
  MEAL's template, or stopped. The word comes with an icon, never colour
  alone.
- **Counts.** Each count opens the existing place for that work, filtered to
  the row:
  - Tasks open in the card's fold.
  - Files go to the docs section, read-only (decision 8).
  - Risks go to the risk register, Targets to the plan or targets view, and
    Reports to the reports section.
  
  Nothing else is copied into the card.
- **Edit** (manage-centers, the responsible, the program's manager) changes
  joined on, sectors and the working week. The responsible and the HR centers
  are still changed on the proposal form, as today.
- **Stop** opens a small form with the date and the reason. It is an action
  form, not a page for the center.
- **Accept or decline** for the responsible stays where it already is.
- **Order.** Running rows come first, waiting rows next, stopped rows last
  and greyed.

### 6.4 Everything that pointed at a project

- **The 46 `projects.show` links.** They point to `proposals.show` with the
  `#center-{id}` anchor, which opens the Centers section. They live in:
  calendar, tasks, risks, targets, programs, donors, strategies, funding
  agreements, notifications (`SubjectLinks`, `QuickActions`), desk panels,
  file cards and admin cities.
- **The embedded mode of `proposals.show`** (`$embedded`, the tab strip,
  `_story-proposal`) goes with the project page, its only host. Each tab
  partial that only the strip used is deleted. Before deleting one, the
  builder checks that the folded sections do not include it.
- **Old project links.** `projects/{slug}` stays as a redirect-only route
  (named `legacy.center`). It uses `location_redirects`, answers with a 301,
  and gives a 404 for an unknown slug.
- **Desk.**
  - Delete the `projects` card, the `flow` card, Glance's "running" figure and
    the Ask "new project" entry.
  - Remove the Shortcuts and Destinations entries.
  - Saved desk layouts that hold the removed cards load without them.
- **Funding agreement Gantt** (`BuildsPortfolioGantt`). It stays, draws each
  center over its period, and links to the Centers section.
- **Notifications.**
  - `project.*` events become `location.*`.
  - They are kept: owner and assignment events, `reassign`, `sectors_changed`,
    `baseline_saved`, `period_changed` (now "dates changed") and `stopped`
    (was `closed`).
  - Dropped: activated, approved, archived, created, deleted, ended, reopened,
    restored, started and status_changed.
  - `ProjectDatesScanner` is deleted (proposal deadlines cover it), and
    `ProjectRecipients` merges into `LocationOwnedRecipients`.
- **Permissions.**
  - `projects.view` and `projects.create` are deleted. `projects.create` has
    nothing to create since Y-17.
  - `projects.update` and `projects.delete` become `proposals.manage-centers`
    (Managers, General Manager).
  - `ProposalLocationPolicy` uses it, and keeps the responsible's and the
    program manager's rights.
  - **Seeing centers (decision 9).** `ProposalPolicy::view` gains one arm:
    the roles that held `projects.view` (Team Member, Media Team, MEAL,
    Managers) may open a proposal that is approved or active.
    - It is a new permission, `proposals.view-funded`, given to those four
      roles, so access stays configurable.
    - Builder's call (2026-12-09): "running" here means approved by the
      donor (`isApprovedByDonor()`: approved, active, final reports,
      completed), so the delivery history these roles see today stays
      visible. Drafts, the pipeline and rejected proposals stay closed to
      them.
    - `proposals.view`, the reviewer rule and the responsible rule are
      unchanged.
    - Money and funding papers stay behind their own permissions, as today.
  - `proposals.index` stays with `proposals.view`. These roles reach a
    proposal through links, not the register.
- **Words.**
  - `lang/{en,ar}/projects.php` is deleted. The strings that survive move to
    `lang/{en,ar}/centers.php`, with Arabic plurals in explicit ranges.
  - "Project" or "Projects" in other lang files (`common.projects`,
    `proposals.*`, desk cards) becomes "Center" or "Centers".
- **Classes.**
  - Deleted: `ProjectPace` and `ProjectStage`, unless something outside the
    deleted screens uses them (the builder checks).
  - `BuildsProjectGantt` becomes `BuildsLocationGantt`.
  - `RealProjectsSeeder` becomes `RealPlacesSeeder`.
  - `components/projects/*` moves to `components/centers/*`.
  - `ui/project-funding-badge` and `ui/project-number` are renamed if they are
    still used, deleted if not.

### 6.5 Tests

Following `.ai/rules/tests.md` and the project's testing skill:

- **New tests:**
  - the period and state rule (PHP and SQL agree);
  - the data migration (each status and date case);
  - `StopLocation` (rights, BOLA, the history entry, one HR center of
    several);
  - the Centers section (card state words, counts, old-link anchors, flat
    query count for 20 rows, en and ar);
  - `proposals.view-running` (each of the four roles opens a running
    proposal and is refused a draft; money stays hidden);
  - the legacy redirect (301 and 404);
  - permissions coverage;
  - a guard test that no file outside merged migrations names `Project`,
    `projects.show` or `ProjectStatus`.
- **The 79 existing test files** are converted. A test that only checks
  behaviour that no longer exists is **listed for the user's approval before
  it is deleted**.
- **Running tests:** only the affected files, one Pest run at a time, never
  the full suite.

## 7. Approaches considered

- **A. Place only** (chosen). A center keeps where, who, how many, the working
  week, sectors and the joined/stopped dates. Its lifecycle and page go. This
  is what the user described, and it is the biggest cleanup.
- **B. Keep the lifecycle, move the screen.** Smaller and safer, but the
  "project" would survive under the hood. Rejected.
- **Keep a "Centers" directory.** Rejected (decision 3): "completely", and the
  house rule "remove before adding".

## 8. Constraints

- **Environment:** PHP runs through `.\php.cmd`, never bare `php`. Laravel 13,
  Livewire 4, Flux.
- **Rules to read first:** the `.ai/rules` files for every touched path
  (`pages.md`, `proposals.md`, `projects.md`, `views.md`, `ui.md`, `models.md`,
  `migrations.md`, `database-migrations.md`, `desk.md`,
  `views-components-notifications.md`, `policies.md`, `tests.md`).
- **Git:** nothing is committed without the user's go. The user's own
  `artisan dev` owns ports :8000 and :5173, so never start a second dev server.
- **Real data:** migrations run on the local database only after a dump, and
  never on production.

## 9. Left to the builder

- The order of the work and how it is cut into slices.
- The exact column-rename technique.
- The wording of each surviving string, within the en/ar rules.
- Whether the period lives in a support class or on the model.
- How saved desk layouts drop the removed cards.
- Which `Project*` helpers turn out to be still used.
