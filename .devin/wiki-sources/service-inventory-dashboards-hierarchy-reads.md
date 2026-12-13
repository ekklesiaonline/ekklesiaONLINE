# Service Inventory — Dashboards and hierarchy reads

Generated reference for DeepWiki steering on 2026-12-13. This file is a static inventory generated from the PHP files in `app/Services/`; consumer paths come from a direct class-name scan of production PHP and must be re-verified before refactoring. This section contains 6 services. Wiki pages using this file must transcribe every service row and must not replace named services with “implied” placeholders.

### Dashboards and hierarchy reads (6)
- `DioceseDashboardDataService` — Read-side query assembly for the diocesan dashboard: membership overview, parish summary rows, attendance aggregates/trends, and the localized recent-network-activity feed. Primary consumers: `Diocese/Controllers/Dashboard.php`.
- `HierarchyService` — Read-side lookups for the province → diocese → parish hierarchy: option lists for forms, parent-child validity checks, and name resolution. Primary consumers: `Clergy/Controllers/Members.php`, `MemberPortal/Controllers/LeadershipPositions.php`, `MemberPortal/Controllers/Profile.php` (+3 more).
- `MemberDashboardDataService` — Assembles all personal-data sections for the /me dashboard. Wraps the existing per-person model/service methods so the controller stays thin. Primary consumers: `MemberPortal/Controllers/MyDashboard.php`.
- `ParishDashboardDataService` — Assembles parish-level KPI data for the parish admin dashboard. Extracts the inline query-builder logic that was previously in MemberPortal\Controllers\Dashboard::index() into a testable service. Primary consumers: `Parish/Controllers/Dashboard.php`.
- `ProvinceDashboardDataService` — Read-side query assembly for the provincial dashboard: date ranges, attendance aggregates, membership/status overviews, diocese summary and health rows, province totals, and recent-services feeds. Primary consumers: `Province/Controllers/Dashboard.php`.
- `ProvinceStaffDirectoryService` — Read-side staff directory for the province-admin members index: province-level staff (provinceadmin group) and the read-only diocesan staff section (diocesanadmin/parishadmin/clergy within the province. Primary consumers: `Clergy/Controllers/Members.php`.
