# Attendance, events, follow-up and messaging commands

Generated reference for DeepWiki steering on 2026-12-13. Rows were extracted from each command class `$name`, `$usage`, and `$description`, then cross-referenced against `docs/CRON_SCHEDULE.md`. Wiki pages using this file must transcribe every row before adding explanatory prose.

| Command | Usage | Responsibility | Schedule | Source |
|---|---|---|---|---|
| `followup:apply-default` | `followup:apply-default [options]` | Clone the best upstream default follow-up sequence (diocesan → global) into parishes that do not have a default sequence. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/ApplyDefaultFollowupSequence.php:13` |
| `followup:backfill` | `followup:backfill [--parish <id>] [--dry-run]` | Schedule follow-up sequences for visitors that have no log entries yet. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/BackfillFollowups.php:27` |
| `sms:process` | `sms:process [--limit <n>] [--parish <id>] [--dry-run]` | Process pending queued SMS messages from the sms_queue table. | Every 30 minutes | `app/Commands/ProcessSmsQueue.php:29` |
| `events:publish-due` | `events:publish-due` | Publishes draft events whose scheduled publish_at time has passed. | Every 15 minutes (documented schema caveat: `event.publish_at` has no migration) | `app/Commands/PublishDueEvents.php:20` |
| `service-metrics:refresh` | `service-metrics:refresh [--from 2026-01-01] [--to 2026-12-31] [--rolling-days 35] [--diocese 2] [--parish 9] [--rebuild-period-buckets]` | Refreshes service-metrics-based Sunday aggregate tables without using member attendance write paths. | Daily 01:30 via `build/service_metrics_refresh_cron.sh` | `app/Commands/RefreshServiceMetrics.php:11` |
| `followup:send` | `followup:send [--parish <id>] [--dry-run]` | Dispatch all pending due followup log entries (email, text, call, mail, gift). | Daily 08:00 | `app/Commands/SendFollowups.php:27` |
| `attendance:sync-diocesan-aggregates` | `attendance:sync-diocesan-aggregates [--from 2026-01-01] [--to 2026-12-31] [--rolling-days 35] [--diocese 2] [--parish 9]` | Builds diocesan monthly Sunday and weekday attendance aggregates for dashboard reads. | Daily 01:45 | `app/Commands/SyncDiocesanAttendanceAggregates.php:11` |
| `attendance:sync-sunday-service-metrics` | `attendance:sync-sunday-service-metrics [--from 2026-01-01] [--to 2026-12-31] [--rolling-days 35] [--diocese 2] [--parish 9] [--rebuild-period-buckets] [--verify-rollups]` | Builds Sunday service-level attendance metrics (present/communion) from service_metric for dASA calculations. | Weekly Sunday 21:30 via `build/cron_sync_sunday_service_metrics.sh` | `app/Commands/SyncDiocesanSundayServiceMetrics.php:13` |
| `volunteers:remind` | `volunteers:remind [--days <n>] [--parish <id>] [--dry-run]` | Email reminder to volunteers whose shift is N days away (default: 2). | Daily 07:30 | `app/Commands/VolunteerRemind.php:29` |
