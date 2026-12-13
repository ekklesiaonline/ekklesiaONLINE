# Authentication Routing and Registration Facts

Generated reference for DeepWiki steering on 2026-12-13. Use this file as the authoritative checklist for the Authentication, Registration and Session Security page.

## Route shadowing and public aliases

- `POST login/magic-link` is registered before Shield routes, so `App\Controllers\Auth\ScopedMagicLinkController::loginAction` shadows Shield's handler; `GET login/verify-magic-link` is also shadowed while preserving the `verify-magic-link` route name (`app/Config/Routes.php:11-20`).
- Shield routes load with `except => ['register']` (`app/Config/Routes.php:22-23`), and registration is redefined by `RegisterController` at GET `/register`, GET `/register/parishes`, and POST `/register` (`app/Config/Routes.php:49-52`).
- `forgot-password` and `reset-password` redirect to `login/magic-link` (`app/Config/Routes.php:25-27`).
- `churches`, `parishes`, and `parish` legacy URLs redirect to `parish_list` (`app/Config/Routes.php:28-36`).
- `GET /health` is public while `GET /health/ready` requires session plus `permission:system.admin` (`app/Config/Routes.php:38-40`).
- Public digital connection cards are `GET/POST connect/:alphanum` handled by `Clergy\Controllers\Import` (`app/Config/Routes.php:229-230`).
- Filter behavior is in `app/Config/Filters.php`: aliases at 41-70, testing-environment alterations at 73-93, global chain at 129-257, `invalidchars` commented out at 148, and auth/API rate-limit registrations around 435-455.

## Registration-through-landing sequence

```mermaid
sequenceDiagram
    participant U as "User"
    participant R as "RegisterController"
    participant A as "ScopedEmailActivator"
    participant P as "ProfileOnboarding"
    participant M as "RegistrationApprovalService"
    participant S as "Session/device security"
    participant B as "BaseController"

    U->>R: "POST /register with parish_id"
    R->>R: "validate parish hierarchy and Shield registration rules"
    R->>A: "start register action"
    A->>U: "send activation email through scoped credential mailer"
    U->>A: "open activation link and submit token"
    A->>P: "activated session reaches /profile/complete"
    U->>P: "submit profile, province, diocese, and parish"
    P->>P: "sync person, ensure primary parish_affiliation, start person_onboarding"
    P->>P: "mark user_registration_requests pending_review"
    P->>M: "elevated admins may self-auto-approve; otherwise parish/diocese review"
    M->>P: "approval assigns allowed role and writes approved status"
    U->>S: "subsequent login or new device"
    S->>U: "email 2FA and/or device verification challenge when in scope"
    S->>B: "authenticated request passes session filters"
    B->>U: "resolveDashboardScope() landing route"
```

Key implementation checkpoints: `app/Controllers/Auth/RegisterController.php:18-65` and `121-132`; `MemberPortal/Controllers/ProfileOnboarding.php:225-331`; `app/Services/RegistrationApprovalService.php:10-16`, `64-85`, and `92-105`; `app/Controllers/BaseController.php:1026-1177`.
