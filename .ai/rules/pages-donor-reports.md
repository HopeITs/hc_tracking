---
paths:
  - 'resources/views/pages/donor-reports/**'
---

# Pages Donor Reports

## Donor reports list removed; everything goes through the Report Tracker (2026-12-07)
Supersedes the 2026-11-06 list rules and "lead back to donor-reports.index". There is no donor reports list page: `donor-reports.index` is only a permanentRedirect to `/active-reports?kind=donor`, kept as a `Destinations::TrackerOnly` destination (rule: reports.view AND viewAny DonorReport) because it keys the Donor reports desk card. The report page and the builder lead back to the Report Tracker Donor view (Back + first crumb `titles.active_reports`) when the viewer has reports.view, else to the Desk. The builder ("Donor report builder") is a button in the Tracker's Donor view actions (reports.aggregate) and the agreement's "Compose report"; never a sidebar or Ask page. Donor report due/overdue notifications open the report itself (DeadlineCatalog link: []). Do not bring the list back without asking the user.
