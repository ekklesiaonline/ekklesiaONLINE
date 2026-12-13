# Identity, directory, clergy and governance commands

Generated reference for DeepWiki steering on 2026-12-13. Rows were extracted from each command class `$name`, `$usage`, and `$description`, then cross-referenced against `docs/CRON_SCHEDULE.md`. Wiki pages using this file must transcribe every row before adding explanatory prose.

| Command | Usage | Responsibility | Schedule | Source |
|---|---|---|---|---|
| `people:audit-affiliation-drift` | `people:audit-affiliation-drift` | Audit parish_affiliation/profile status columns for drift between redundant fields. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/AuditAffiliationDrift.php:25` |
| `leadership:audit-eligibility` | `leadership:audit-eligibility [--parish <id>] [--all]` | Audits leadership positions against appointee eligibility requirements. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/AuditLeadershipEligibility.php:17` |
| `user:check` | `user:check <user_id>` | Check profile and groups for a user by ID. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/CheckUserProfile.php:12` |
| `clergy:expire-transfers` | `clergy:expire-transfers [--apply]` | Dry-run or void unpresented Letters Dimissory past their six-month validity window. | Daily 03:20 via `build/clergy_expire_transfers_cron.sh` | `app/Commands/ExpireClergyTransfers.php:21` |
| `person:link-profiles` | `person:link-profiles [--parish 9] [--dry-run]` | Find profiles with missing person_id and link them to canonical person rows. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/LinkPersonProfiles.php:12` |
| `parish:merge-ueid` | `parish:merge-ueid [--source <path>] [--apply]` | Parses docs/UEID.md and merges parishes into parishes using diocesan alias matching. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/MergeUeidParishes.php:11` |
| `person:diagnose` | `person:diagnose` | Diagnose canonical person identity schema and data health. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/PersonDiagnose.php:11` |
| `clergy:reconcile-grants` | `clergy:reconcile-grants [--apply]` | Dry-run or prune only provenance-tracked expired or revoked clergy office/delegation grants. | Hourly at :15 via `build/clergy_reconcile_grants_cron.sh` | `app/Commands/ReconcileClergyGrants.php:14` |
| `directory:sync-ueid` | `directory:sync-ueid [--source <path>] [--format json|csv] [--apply] [--default-province-id <id>] [--deactivate-missing] [--preserve-inactive]` | Sync dioceses and parishes from UEID JSON/CSV using ParishUEID as the stable key. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/SyncUeidDirectory.php:11` |
| `directory:verify-readiness` | `directory:verify-readiness [--strict]` | Verify that province, diocese, and active parish tables are populated with valid parent links before go-live. | Manual/not scheduled in `docs/CRON_SCHEDULE.md` | `app/Commands/VerifyDirectoryReadiness.php:12` |
