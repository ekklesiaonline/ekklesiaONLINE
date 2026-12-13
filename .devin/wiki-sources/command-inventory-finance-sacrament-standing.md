# Finance, sacrament and standing commands

Generated reference for DeepWiki steering on 2026-12-13. Rows were extracted from each command class `$name`, `$usage`, and `$description`, then cross-referenced against `docs/CRON_SCHEDULE.md`. Wiki pages using this file must transcribe every row before adding explanatory prose.

| Command | Usage | Responsibility | Schedule | Source |
|---|---|---|---|---|
| `finance:audit-coa-categories` | `finance:audit-coa-categories` | Reports chart accounts and transactions without a valid hierarchical category. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/AuditChartAccountCategories.php:11` |
| `finance:audit-readiness` | `finance:audit-readiness [--parish <id>] [--provision] [--created-by <user-id>]` | Audits parish fund readiness and optionally provisions a default fund for parishes with no funds. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/AuditFinanceReadiness.php:12` |
| `standing:refresh` | `standing:refresh [--year 2026]` | Refreshes member_standing_summary snapshots for a year. | Weekly Sunday 23:00 | `app/Commands/RefreshGoodStanding.php:11` |
| `sacraments:reconcile` | `sacraments:reconcile [options]` | Reconcile baptism/confirmation flags + profile dates from sacramental_record (canonical). | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/SacramentsReconcile.php:21` |
| `finance:sync-journal-history` | `finance:sync-journal-history [--parish <parish_id>] [--year <year>] [--dry-run]` | Synchronizes historical donations and expenses into general ledger double-entry journal entries. | Daily 03:00 | `app/Commands/SyncJournalHistory.php:12` |
| `pledge:sync-fulfillment` | `pledge:sync-fulfillment [--parish <parish_id>] [--year <year>] [--dry-run]` | Synchronizes annual pledge fulfilled_amount and status from member tithe donations. | Daily 03:10 | `app/Commands/SyncPledgeFulfillment.php:12` |
