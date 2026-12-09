# Special Donor Report Builder — Design

**Date:** 2026-12-09 · **Branch:** monthly-report-template-edits · **Mockup (source of truth for the look):** https://claude.ai/artifact/UdYWt5EvXrXX4CLpivyLPK

## Intent

The Donor report builder (`donor-reports.compose`, the button in the Report Tracker's Donor view) is **only for special donor reports**, the ones outside the normal schedule. Regular donor reports keep their own flow (funding agreement page, report page, Report Tracker) and never appear in the builder. Today's builder is a bare form (proposal dropdown → period type → typed month → Preview → long scroll → Save). The new builder is a guided, live page: choices on the left, the report on the right.

## Decisions by the owner (2026-12-07 / 2026-12-09)

1. The person chooses **the months** (any range), **which parts show** (indicators, narratives, supporting files, finance), **which indicators** and **which centers**.
2. Flow: **Program first** → the list shows only that program's **Active** proposals (status `Active` only) → ticking a proposal shows all its info on the right → months come from the proposal's grant dates; months outside the grant are **locked** (months not finished yet too) → "what the report shows" fills from what the proposal really has → Save and track.
3. **Several proposals** in one report, but **same donor only**: after the first tick, other donors' proposals are greyed.
4. **Centers** = only the proposal's locations that belong to the chosen program.
5. **One block per proposal** in the report; nothing is added across proposals.
6. After building: **save and track** it (due date + responsible, shows in the Report Tracker).
7. Audience: the donor or inside the organisation, chosen each time.
8. Look: red `#be1f24` and greys only, red only where it guides (step numbers, chosen edge, first/last month, Save, warnings). The proposal list is never one long scroll: the program filter plus search keep it short.

## Goals / non-goals / anti-goals

- **Goal:** a person builds a correct special report in under a minute without guessing which months or parts exist.
- **Non-goal:** changing regular donor reports, their schedule, the agreement page's own report table, or the aggregator's figures.
- **Anti-goal:** a month or part that can be chosen but yields nothing; a special report that silently becomes a "version" of a regular report; mixing donors.

## Approaches considered

| | Approach | Trade-off |
|---|---|---|
| **A (chosen)** | Keep `donor_reports.donor_proposal_id` as the **lead** agreement (first ticked proposal; all share one donor, so every existing reader that shows the donor stays right). Add a pivot listing every agreement, a `series` column so special reports never collide with regular versions, and `program_id`. Snapshot `schema_version: 2` holds one v1 block per proposal plus the settings. | ~30 readers keep working untouched; only readers that must show "several proposals" change. |
| B | Make `donor_proposal_id` nullable and move every report to a pivot. | Clean model, but touches every reader (desk, calendar, gantt, agreement page, digests, tracker, seeders). Too wide. |
| C | One `donor_reports` row per proposal, grouped. | The user asked for one report; the Tracker would show N rows and N tasks. |

## Design

### Data
- `donor_reports.series` string(36), default `''`. Regular reports keep `''`. Each special save gets a new UUID; Regenerate keeps it and adds a version.
- Unique key becomes `(donor_proposal_id, type, period_start, period_end, series, version)`. Everything that groups "the same report" (`insertNextVersion`, show page `versions()`, `DeskWork::newestVersions`, `SyncReportTask::releaseSuperseded`) adds `series`.
- `donor_reports.program_id` nullable FK → `programs`, null on delete. It is set for special reports, and the Report Tracker's program filter then works for them.
- Pivot `donor_proposal_donor_report` (`donor_report_id` cascade, `donor_proposal_id` restrict, `sort`, timestamps, unique pair) lists every agreement of a special report, the lead included.
- A special report is stored as `type = narrative`, `period_type = custom` *(builder's call: the Narrative/Financial switch is gone; the Finance part replaces it)*.

### Snapshot v2
`{schema_version: 2, kind: 'special', generated_at, generated_by, program: {id, name}, period: {type: 'custom', start, end, months[]}, settings: {parts[], hidden_indicators: {proposalId: [indicator_id]}, hidden_centers: {proposalId: [location_id]}}, proposals: [ v1 aggregate payload, filtered ]}`. Parts that are off are **absent** from each block. Readers branch on `schema_version`.

### Builder page
- Left rail, 5 numbered blocks: **1 Program** (cards with active-proposal counts; programs with none are disabled) → **2 Proposals** (checkbox rows; search shown above 5 rows; blocked rows greyed with the reason: *No funding agreement yet*, *Grant dates are not set*, *Another donor*) → **3 Months** (range summary, quick chips *Whole grant so far / Last 3 / Last 6 / This year*, year grids of 6×2 month buttons, click first then last) → **4 What the report shows** (4 switches, each saying what exists in those months or locked "None in these months"; Finance only for `funding-agreements.view`; folds *Which indicators* / *Which centers*) → **5 Save and track** (name with auto placeholder, audience, due date, responsible). A sticky Save bar says what is still missing.
- Right side: an empty state naming the next step, then a cover and one block per proposal (about-card: donor, numbers, contract, program, centers, grant bar with chosen months, 4 small counts; then the report).
- Live: every choice re-renders the report, with no Preview button. `?proposal=<id>` (from the agreement page and the report page) preselects that proposal's program and ticks it when it is eligible.

### Out of scope
Regular donor reports, the agreement page's report table, desk card wording, calendar/gantt.

## Left to the builder
Exact Tailwind classes, partial split, Alpine vs Livewire for the month grid clicks, and copy polish in Arabic.
