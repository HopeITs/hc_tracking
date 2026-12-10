---
paths:
  - 'app/Notifications/Alerts/**'
---

# Alerts

## Scheduled alerts: one delivery path, working days, admin thresholds
Every scheduled alert goes through AlertDispatcher (RecipientFilter → AlertLedger::claim → notify). Stage keys embed the date they depend on (due date, stall start, ISO week, year) so a moved date or status change re-arms naturally. Day counts always use WorkingCalendar; thresholds always come from NotificationSettings (admin page /admin/notification-settings, defaults in config/notifications.php), never literals. Scanner tests must assert on the records they create, not on "nothing else exists" — factories create related centers and proposals with random dates that land in the scan window.

## Escalation catch-up window, no stalled tranches, ISO weeks
User decisions 2026-09-23. Escalations fire only while days overdue is in [threshold, threshold + escalation_catch_up_days) (admin setting, default 3), so items overdue long before the first scan keep overdue reminders but are never escalated. Late tranches get the overdue/escalation chain only; StalledScanner has no transfers. Every scanner (off-track and data-gap included) skips non-working days. Weeks are ISO (Monday start): always startOfWeek(CarbonInterface::MONDAY) / WorkingCalendar::startOfIsoWeek, never bare startOfWeek() — Carbon starts an Arabic week on Saturday.

## Paused centers (inactive HR center) are excluded from deadline and scanner alerts, except report work (D-66)
A center (a `ProposalLocation` row) whose HR center (`proposal_location_centers.center_id`) is inactive in HR is paused (`ProposalLocation::isPaused()` / `hasInactiveCenter()`; field work, `city_wide`, never is). Every scanner and `DeadlineCatalog` drops its items through one of two scopes, never by re-reading HR inside a loop: `ProposalLocation::notPaused()` on row queries and `Task::notPaused()` on task queries (indicators filter on `ProposalLocation::pausedIds()`). Both are SQL over the remembered inactive-center id list from `HrCenter::inactiveIds()`, no cross-connection `whereHas`. Report work keeps firing: report deadlines, donor-report items, monthly-report items and report tasks. Nothing is closed or blocked; only alerts pause. A paused center is not a stopped one: stopping is `stopped_on` (see projects.md).
