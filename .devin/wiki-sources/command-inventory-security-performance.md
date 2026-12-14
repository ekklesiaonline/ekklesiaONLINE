# Security and performance commands

Generated reference for DeepWiki steering on 2026-12-14. Rows were extracted from each command class `$name`, `$usage`, and `$description`, then cross-referenced against `docs/CRON_SCHEDULE.md`. Wiki pages using this file must transcribe every row before adding explanatory prose.

| Command | Usage | Responsibility | Schedule | Source |
|---|---|---|---|---|
| `encryption:audit` | `encryption:audit [--days=N] [--email] [--to=addr]` | Audit logs for decryption failures; optionally email ops digest. | Daily 06:15 with `--email` | `app/Commands/EncryptionAudit.php:33` |
| `encryption:benchmark` | `encryption:benchmark [iterations]` | Microbenchmark enc:v1 encrypt/decrypt and blind-index ops. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/EncryptionBenchmark.php:12` |
| `encryption:field-check` | `encryption:field-check <table> <id> <col1,col2,...>` | Verify enc:v1: fields decrypt and *_hash blind indexes match the plaintext. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/EncryptionFieldCheck.php:12` |
| `encryption:rehash-indexes` | `encryption:rehash-indexes [--dry-run] [table ...]` | Recompute phone_hash/email_hash blind indexes under the current blindIndexKey. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/EncryptionRehashIndexes.php:26` |
| `encryption:rotate` | `encryption:rotate [--dry-run] [surface ...]` | Re-encrypt all encrypted fields under the current encryption.key. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/EncryptionRotate.php:33` |
| `optimize:benchmark` | `optimize:benchmark [--parish 1] [--start-date 2026-01-01] [--end-date 2026-12-31] [--enable-slow-log] [--slow-log-threshold-ms 200]` | Runs Phase 5 performance baselines for representative DB and cache reads. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/PerformanceBenchmark.php:17` |
| `optimize:query-audit` | `optimize:query-audit [--strict]` | Checks optimization indexes and runs EXPLAIN plans for critical queries. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/QueryOptimizationAudit.php:11` |
| `system:maintenance` | `system:maintenance [status\|on\|off] [--message="..."]` | Show or change application maintenance mode. | Manual operational command in `docs/CRON_SCHEDULE.md`; not cron-scheduled | `app/Commands/SystemMaintenance.php:15` |
