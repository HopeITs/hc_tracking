---
paths:
  - '{resources/views/pages/donor-reports/**,app/Actions/DonorReports/**,app/Support/SpecialDonorReports.php,app/Models/DonorReport.php,database/migrations/**}'
---

# Models Migrations

## Donor report builder = special reports only (2026-12-09, supersedes the old builder lines)
Supersedes every older "builder" line in donor-reports.md / pages-donor-reports.md (Preview button, period types, proposal dropdown, ?proposal from agreement/report page). The builder (donor-reports.compose, reached only from the Report Tracker Donor view) builds SPECIAL reports: Program → Active proposals (status Active only, real donor, project kind) of ONE donor → months inside their grants (outside and unfinished months locked) → parts/indicators/centers → save and track. Regular reports are never composed there; the report page and agreement page have no builder button (owner decision).
Storage: donor_reports.donor_proposal_id = lead agreement (first ticked); `series` ('' regular, UUID special) is in the unique key and in every "same report" grouping (insertNextVersion, show versions(), DeskWork::newestVersions, SyncReportTask::releaseSuperseded); `program_id` set; pivot donor_proposal_donor_report lists all agreements (RESTRICT, so DeleteFundingAgreement also checks specialReports()). Snapshot schema_version 2 = settings + one v1 block per proposal on the program's locations only; absent key = part switched off. Readers branch on schema_version.
