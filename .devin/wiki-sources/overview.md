# Overview Required Facts and Diagrams

Generated reference for DeepWiki steering on 2026-12-13. Use this file as the authoritative onboarding outline for the Overview page. The wiki page must include all three Mermaid diagrams below verbatim or with only trivial formatting changes, then explain each briefly. Use double-quoted labels and no color directives.

## Verified stack and hierarchy

- `composer.json:12-18` constrains PHP `^8.5`, `codeigniter4/framework` `^4.7`, and `codeigniter4/shield` `^1.4`.
- `composer.lock` currently installs framework v4.7.7 and Shield v1.5.0. `AGENTS.md:5` still states Shield 1.4+ as v1.4.1; distinguish that historical statement from the declared constraint and lockfile version.
- Dashboard hierarchy is System → Province → Diocese → Parish → Personal (`AGENTS.md:7-13`). Deanery is geographic beneath diocese, not an administrative tier.
- `BaseController::isElevatedAdmin()` is at `app/Controllers/BaseController.php:178-181`; `resolveDashboardScope()` is at `app/Controllers/BaseController.php:1026-1127`.

## Request lifecycle

```mermaid
flowchart TD
    A["HTTP request"] --> B["app/Config/Routes.php"]
    B --> B1["Scoped Shield shadow routes and legacy redirects"]
    B --> C["Module Config/Routes.php files"]
    B1 --> D["Global and route filters"]
    C --> D
    D --> D1["session and permission:* filters"]
    D --> D2["loginRateLimit and apiRateLimit filters"]
    D --> D3["RegistrationGateFilter"]
    D --> D4["ForcePasswordResetFilter"]
    D --> D5["DeviceVerificationFilter and scope filters"]
    D1 --> E["Controller"]
    D2 --> E
    D3 --> E
    D4 --> E
    D5 --> E
    E --> F["Domain service"]
    F --> G["Scoped model query"]
    G -->|"parish_id unless BaseController::isElevatedAdmin()"| H["Database"]
    F --> I["View, redirect, or JSON response"]
```

## Canonical identity chain

Table and field names were checked against `app/Database/Migrations`, `app/Models`, and the baseline `app/Database/canonical_schema_tables.sql`. Early base tables are represented in the canonical schema baseline while later migrations alter them incrementally. `parish_affiliation.membership_status` is canonical; `is_member` is generated.

```mermaid
flowchart LR
    U["users<br/>id, active"] -->|"users.id = user_person.user_id"| UP["user_person<br/>user_id, person_id, is_primary"]
    P["person<br/>id canonical pastoral identity"] -->|"person.id = user_person.person_id"| UP
    U -->|"users.id = profile.user_id"| PR["profile<br/>user_id, person_id, parish_id, portal_access"]
    P -->|"person.id = profile.person_id nullable"| PR
    P -->|"person.id = parish_affiliation.person_id"| PA["parish_affiliation<br/>parish_id, person_id, linked_user_id, membership_status"]
    U -->|"users.id = parish_affiliation.linked_user_id nullable"| PA
    PC["parish<br/>id"] -->|"parish.id = parish_affiliation.parish_id"| PA
```

## Module map

The eight PSR-4 modules are declared in `composer.json:30-37`. The `app/Controllers/System*` controllers remain outside those modules.

```mermaid
flowchart TD
    R["app/Config/Routes.php"] --> P["Province module"]
    R --> D["Diocese module"]
    R --> C["Clergy module"]
    R --> PA["Parish module"]
    R --> W["Worship module"]
    R --> F["Finance module"]
    R --> V["Volunteer module"]
    R --> M["MemberPortal module"]
    R --> S["app/Controllers/System* outside modules"]
    S --> S1["SystemDashboard, SystemOverview, SystemMissionOutcomes"]
    S --> S2["SystemProvinces, SystemDioceses, SystemAdminUsers, SystemPrimary"]
    S --> S3["SystemSettings, SystemAudit, SystemEmailSettingsController"]
    S --> S4["SystemEvents, SystemEventCalendars, SystemFollowupWorkflow"]
    S --> S5["SystemChartOfAccounts, SystemDiocesanOrdinaries"]
    S --> S6["SystemAdminService trait shared by system controllers"]
```

## Required relevant-source header

The Overview relevant-source header must cite at minimum `composer.json`, `composer.lock`, `AGENTS.md`, `app/Config/Routes.php`, `app/Controllers/BaseController.php`, `app/Database/canonical_schema_tables.sql`, and `phpunit.xml.dist`; it must not consist only of clergy-review files.
