# Service Inventory — Worship, events, and groups

Generated reference for DeepWiki steering on 2026-12-13. This file is a static inventory generated from the PHP files in `app/Services/`; consumer paths come from a direct class-name scan of production PHP and must be re-verified before refactoring. This section contains 6 services. Wiki pages using this file must transcribe every service row and must not replace named services with “implied” placeholders.

### Worship, events, and groups (6)
- `EventCoverUploadService` — Validates, stores, and removes event cover image uploads in the protected upload tree. Primary consumers: `Clergy/Controllers/Events.php`, `Province/Controllers/Events.php`, `Province/Controllers/ProvinceEventsManage.php` (+1 more).
- `EventPublishService` — Publishes due draft events when the publish_at column exists, failing closed when schema drift leaves it unavailable. Primary consumers: `Clergy/Controllers/Events.php`, `app/Commands/PublishDueEvents.php`, `app/Controllers/SystemEvents.php`.
- `EventScheduleService` — Normalizes event schedule payloads, combines date/time values, and encodes recurrence days. Primary consumers: `Clergy/Controllers/Events.php`, `Province/Controllers/Events.php`, `Province/Controllers/ProvinceEventsManage.php` (+1 more).
- `EventVisibilityService` — Enforces event audience visibility and management rights across public, member, parish, diocese, province, and system scopes. Primary consumers: `MemberPortal/Controllers/PublicAssets.php`, `app/Config/Routes.php`, `app/Config/Services.php`.
- `SmallGroupService` — Small-group membership lifecycle. Membership is keyed by the canonical person_id. Primary consumers: `Clergy/Controllers/Groups.php`.
- `WorshipServiceDataService` — Data/persistence helpers for worship service records: validation rules, business-rule checks, POST payload assembly, related-data upserts, JSON field decoders, and defensive liturgical/metric lookups. Primary consumers: `Worship/Controllers/Services.php`.
