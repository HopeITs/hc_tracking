---
paths:
  - '{app/Actions/Proposals/**,app/Actions/Locations/**,app/Models/ProposalLocation.php,resources/views/pages/proposals/**}'
---

# Projects

## A center is a place inside its proposal; it has no page and no lifecycle (2026-12-09)
The project page, the Projects directory, `ProjectStatus` and the `projects.*` routes and permissions are gone (spec docs/superpowers/specs/2026-12-09-project-removal-design.md). A center is a `ProposalLocation` row (proposal × city × program, with its HR centers in `proposal_location_centers`). In code it is a "location", in the UI a "center" (مركز); never write "project" for it.

- **No stored status.** Read where it stands with `ProposalLocation::state(): LocationState`, `isRunning()`, `isOpen()`, `hasStopped()`, and query with the scopes `running()`, `stopped()`, `open()`, `waitingForTemplate()`, `paused()` / `notPaused()`. Its only dates are `joined_on` / `stopped_on` (+ `stopped_reason`), on each HR center of the row, or on the row itself for field work and a center not set; an empty date means the proposal's (`periodStart()` / `periodEnd()`). Stopping goes through `StopLocation`.
- **Links.** Link to a center with `$row->url()` or `ProposalLocation::urlFor($proposalId, $rowId)` (the proposal page + `#center-{id}`). Old `/projects/{slug}` URLs 301 through `legacy.center` / `legacy.center.file` (`LocationRedirects`).
- **Where it is managed.** The folded Centers section of the proposal page (`_sec-centers`, `ManagesProposalCenters`). Access: `proposals.manage-centers` changes a center (dates, sectors, stop, reassign), the center's responsible keeps working on their own; `proposals.view-funded` lets the delivery roles open a donor-approved proposal. A center's files are listed read-only in the docs section; new files go on the proposal.

## Renewal = new proposal on the same centers; no center chain
A renewal never creates a center by hand (D-30). It is a new `concept note` proposal on the same places, linked through `proposals.previous_proposal_id` and started with `CloneProposalForRenewal` (which writes through `SaveProposal`). There is no renewal-center action. Never copy status, actual dates, files, agreement, reports, reviewers, deliveries or targets. Copy the framework only through `CopyResultTree`, never a second tree-copy routine. Last year's achievement is a reference read via `PlanIndicator::previousYearReference()`.

## Templates to confirm includes placement choices (Y-04, D-77 and D-86)
report-templates/index has three disjoint status buttons: Choose a report (pending placements), New templates, and Lines added. All counts follow the same search and city filters. Pending choices are visible and writable only by the place's responsible MEAL officer or the MEAL Manager slot holder with report-templates.manage. Decisions are locked and stale repeats are refused.

A free place creates its first template. An occupied place waits for an explicit Join or Create decision. Shared library indicators always gain a pending target share. Only selected extra indicators are added, and later prefill runs preserve that selection. Submitted and validated monthly reports are frozen. Drafts acquire confirmed additions only through their normal refresh/build path. Confirming a template (`ConfirmReportTemplate`) is what lets a center run; it is no longer done from a center's own template tab.
