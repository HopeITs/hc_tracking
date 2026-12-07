---
paths:
  - '{resources/views/pages/reports/**,app/Livewire/Concerns/Reports/**,app/Support/Reporting/ReportExtraction.php}'
---

# Reporting

## Monthly matrix: one extraction query and the D-79 filter set
The monthly matrix, its CSV export and (slice 2) the monthly-reports list read figures ONLY through App\Support\Reporting\ReportExtraction::for(ExtractionFilter); none builds its own `where`, so screen and file can never differ (Y-05, D-79). Visible filters: Proposal · City · Program · Center · From · To (months, `Y-m`); Donor, Indicator, Pillar sit behind "More filters". Center values: `c{hrCenterId}`, `field-{cityId}` (D-88 "Field work · city"), `unset` (D-82 "Center not set") — never merged. Center-view row = (template place, library indicator); a D-90 shared target is one row per center, its target counted once in totals. From > To is a field error, never swapped.

## ReportExtraction feeds the matrix and its CSV only; matrix cells open the Report Tracker
Updates the ReportExtraction rule: the monthly-reports list it also fed was removed (2026-12-07). Only the monthly matrix and its CSV export read figures through ReportExtraction::for(ExtractionFilter). A matrix cell (BuildsMonthlyMatrix / ReadsMatrixProgress) now opens the Report Tracker Monthly view (`active-reports.index`, `kind=monthly`) with the program and that month as `from`/`to`; the Tracker has no proposal, city or center filter, so the link is broader than the old list link.
