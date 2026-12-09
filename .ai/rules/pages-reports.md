---
paths:
  - 'resources/views/pages/reports/**'
---

# Pages Reports

## Reports list and "Record a report" removed; reports.show stays (2026-12-07)
Supersedes the reports/index register rules (status buttons, list sort, list search) and "both reports pages use ManagesReportForm": `reports.index` (`/reports`) and the hand-recording form are gone, with every "Record a report"/"New report" entry (indicators, programs, targets, proposals, Ask, quick actions, desk card). Only `reports.show` remains (ManagesReportForm for editing a hand-typed report). A report copied from a monthly report (`monthly_report_id` set) redirects to `monthly-reports.show` when the viewer may view that monthly report. Back, breadcrumb and after-delete go to the Report Tracker. Strategy "late reports" links to `active-reports.index` with `kind=monthly&show=late`.
