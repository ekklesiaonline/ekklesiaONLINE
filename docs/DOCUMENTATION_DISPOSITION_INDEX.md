# Documentation Disposition Index

This index is the explicit per-file inventory required by `DOCUMENTATION_CANONICAL.md`. It prevents date-stamped reports, completed plans, raw source captures, active runbooks, and canonical policies from being mistaken for one another.

## Disposition meanings

- **Canonical/current:** active policy, contract, runbook, reference, or operator guide. Update it in the same commit as related behavior changes.
- **Historical evidence:** point-in-time analysis, implementation evidence, drill evidence, or a completed plan retained in place for traceability. It is not active operational procedure when a canonical document exists.
- **Raw source evidence:** unmodified or source-like upstream material retained for data provenance, not operator procedure.
- **Archived evidence:** moved under `docs/archive/` because it has continuing evidence value but must not clutter the active documentation root.
- **Removed redundant:** deleted because it was a redirect stub, prompt artifact, or duplicate whose useful content is superseded; git history remains the audit trail.

## Current root documentation inventory

| Document | Disposition | Use / constraint |
| --- | --- | --- |
| `docs/AGENT_SKILLS_INDEX.md` | Canonical/current | Contributor/agent documentation precedence and skill index. |
| `docs/API_AJAX_ERROR_CONTRACT.md` | Canonical/current | Canonical API/AJAX validation, CSRF, JSON, status-code, and redaction contract. |
| `docs/ATTENDANCE_DATA_STORAGE_VERIFICATION_REPORT_2026-04-10.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/ATTENDANCE_METRICS_ARCHITECTURE.md` | Canonical/current | Canonical attendance/service-metrics architectural boundary. |
| `docs/AUTHENTICATION_LOGIN_VIEW.md` | Canonical/current | Canonical application-owned login-view contract. |
| `docs/BASELINE_SNAPSHOT_CHECKLIST_2026-03-30.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/CHART_OF_ACCOUNTS_GUIDELINES.md` | Canonical/current | Canonical Episcopal chart-of-accounts and finance-governance reference. |
| `docs/CHILDREN_FAMILY_AND_PAROCHIAL_REPORT_STRATEGY_2026-04-20.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/CHURCH_ADMIN_DASHBOARD_GRAPHICS_LOGIC_VALIDATION_2026-04-10.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/CHURCH_MANAGEMENT_PERMISSIONS_2026-04-23.md` | Canonical/current | Canonical parish management permission rules. |
| `docs/CLERGY_TRANSFER_WORKFLOW.md` | Canonical/current | Canonical Letters Dimissory and inter-diocese clergy-transfer workflow. |
| `docs/CONTENT_SECURITY_POLICY.md` | Canonical/current | Canonical Content Security Policy reference. |
| `docs/CRON_SCHEDULE.md` | Canonical/current | Operator-approved cron schedule matrix and first-run verification expectations. |
| `docs/DASHBOARD_KPI_TILES_UI_STANDARD_2026-04-11.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/DEANERY_AUTHORIZATION.md` | Canonical/current | Canonical deanery geographic-scope authorization guide. |
| `docs/DEEP_ANALYSIS_REPORT_2026_03_31.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/DEPLOYMENT_RUNBOOK.md` | Canonical/current | Canonical go/no-go, deployment, validation, backup, and rollback procedure. |
| `docs/DOCUMENTATION_CANONICAL.md` | Canonical/current | Canonical documentation policy and archive/removal rules. |
| `docs/DOCUMENTATION_DISPOSITION_INDEX.md` | Canonical/current | Canonical inventory of documentation disposition decisions. |
| `docs/DORMANT_NOT_WIRED_DEFER_PLAN_2026-05-10.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/EDGE_RATE_LIMIT_AND_WAF_PLAYBOOK.md` | Canonical/current | Canonical Cloudflare/WAF/rate-limit/HSTS operations playbook. |
| `docs/EKKLESIAONLINE_24_WEEK_GANTT_EXECUTION_MATRIX.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/EKKLESIAONLINE_EXECUTIVE_SUMMARY_24_WEEK_PLAN.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/EMAIL_DELIVERABILITY.md` | Canonical/current | Canonical scoped SMTP, SPF, DKIM, DMARC, and deliverability diagnostic guide. |
| `docs/ENCRYPTION_ALERT_INCIDENT_2026-12-05.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/ENCRYPTION_AT_REST_RELEASE_GATE.md` | Canonical/current | Canonical encryption-at-rest release gate. |
| `docs/ENCRYPTION_DECRYPT_FAILURE_ALERTING.md` | Canonical/current | Canonical decrypt-failure alerting and incident playbook. |
| `docs/ENCRYPTION_KEY_ROTATION_DRILL_2026-12-04.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/ENCRYPTION_KEY_ROTATION_SOP.md` | Canonical/current | Canonical encryption key rotation operating procedure. |
| `docs/ENCRYPTION_PERF_REPORT.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/EPISCOPAL_PAROCHIAL_REPORT_FOR_REFERENCE.md` | Canonical/current | Authoritative parochial-report field and implementation contract. |
| `docs/EPISCOPAL_POLITY_ONBOARDING_PERMISSIONS_REPORT_2026-12-21.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/EVENT_CALENDAR_BOARD_AND_SCOPE_ENFORCEMENT_REPORT_2026-04-11.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/EVENT_CALENDAR_SCOPE_PLAN_PROVINCE_DIOCESE_CHURCH_2026-04-11.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/EVENT_FORM_EXPANSION_AND_CALENDAR_BASELINE_REPORT_2026-04-11.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/EVENT_VISIBILITY_SERVICE_USAGE_SCAFFOLD.md` | Canonical/current | Canonical EventVisibilityService controller usage pattern. |
| `docs/FAMILIES_LOGIC_FLOW_REPORT_2026-04-10.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/FAMILIES_NON_PORTAL_API_CONTRACT_2026-04-11.md` | Canonical/current | Current families non-portal endpoint JSON contract. |
| `docs/FINAL_REPOSITORY_CONTROLLER_OWNERSHIP_SCAN.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/FINANCE_I18N_COMPLETION_REPORT_2026-04-03.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/FOLLOWUP_WORKFLOW_SYSTEM.md` | Canonical/current | Canonical visitor follow-up workflow reference. |
| `docs/GOOD_STANDING_MEMBERS_REPORT_2026-04-09.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/GO_LIVE_TODO_AND_ORPHAN_TABLE_EXPANSION_2026-05-10.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/HOSTGATOR_DEPLOY.md` | Canonical/current | Canonical HostGator production/staging deployment checklist and topology. |
| `docs/I18N_AUDIT_COMPLETION_PHASE_4.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/I18N_CLOSURE_ARTIFACT_REMAINING_MODULES_2026-04-02.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/I18N_IMPLEMENTATION_PLAN.md` | Canonical/current | Canonical multilingual locale strategy and implementation reference. |
| `docs/LAUNCH_READINESS.md` | Canonical/current | Canonical initial-launch approval and evidence record. |
| `docs/LA_TRANSFIGURACION_CONSOLIDATION_REPORT_2026-04-07.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/LEGACY_PATH_RETIREMENT.md` | Canonical/current | Canonical legacy identity/path retirement tracker. |
| `docs/LEGACY_RENAME_ENFORCEMENT_AND_CLEANUP_PLAN_2026-05-10.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/LITURGICAL_DAY_CANONICAL_ALIAS_STRATEGY_2026-04-03.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/LITURGY_I18N_COMPLETION_REPORT_2026-04-03.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/LITURGY_I18N_PLAN_AND_EXECUTION_2026-04-03.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/MEMBERPORTAL_CUTOVER_CHECKLIST.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/MEMBERSHIP_STATUS_SIMPLIFICATION_PLAN.md` | Canonical/current | Canonical membership lifecycle simplification and data-integrity plan. |
| `docs/MEMBERS_PEOPLE_STATUS_NON_PORTAL_FIXES_2026-04-11.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/MEMBER_DONATION_SECURITY_PRIVACY_REPORT_2026-04-01.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/MIGRATIONS_AND_SEEDERS.md` | Canonical/current | Canonical migration-chain and seeder operating reference. |
| `docs/MIGRATION_COMPLETE_REPORT_2026_05_09.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/MIGRATION_PROGRESS_2026_05_09.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/MODULARIZATION_CUTOVER_EXECUTION_PLAN.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/OBSERVABILITY_POLICY.md` | Canonical/current | Canonical logging, monitoring, audit, and redaction policy. |
| `docs/OPTIMIZATION_SUMMARY.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/ORDINARY_AUTHORIZATION.md` | Canonical/current | Canonical ordinary/episcopal authorization guide. |
| `docs/ORDINARY_INSTALL_REVIEW_PLAN.md` | Canonical/current | Canonical implemented ordinary-install review design companion. |
| `docs/ORDINARY_SUCCESSION_PLAN.md` | Canonical/current | Canonical implemented coadjutor/succession design companion. |
| `docs/PARISH_AFFILIATION_WORKFLOW_ANALYSIS_2026-06-27.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/PARISH_REGISTER_AND_FINANCE_POLITY.md` | Canonical/current | Normative parish-register, sacrament, and finance oversight policy. |
| `docs/PEOPLE_MEMBERS_DATA_MODEL_REPORT_2026-04-10.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/PEOPLE_MEMBERS_MEMBERSHIP_PATHWAY_REPORT_2026-08-01.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/PEOPLE_MEMBERS_REFACTOR_2026-04-11.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/PERFORMANCE_GOVERNANCE_LOOP.md` | Canonical/current | Canonical recurring performance-review governance loop. |
| `docs/PHASE4_PHASE5_IMPLEMENTATION_PLAN.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/PROFILE_PICTURE_SECURITY_AND_DELIVERY.md` | Canonical/current | Canonical private-by-default profile-media security and delivery model. |
| `docs/QUERY_OPTIMIZATION_IMPLEMENTATION_SUMMARY.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/QUERY_OPTIMIZATION_PHASE4_RUNBOOK.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/QUERY_OPTIMIZATION_PHASE5_REPORT.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/QUERY_OPTIMIZATION_PHASE6_PLAN.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/QUERY_OPTIMIZATION_PLAN.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/REGISTRATION_MODERATION_AUTHORITY.md` | Canonical/current | Canonical registration moderation authority and polity policy. |
| `docs/REGISTRATION_TO_GOOD_STANDING_FLOW_REPORT_2026-04-10.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/RELEASE_LEDGER.md` | Canonical/current | Canonical sanitized production release ledger. |
| `docs/ROLE_MENU_PERMISSION_POLICY.md` | Canonical/current | Canonical least-privilege role/menu permission matrix. |
| `docs/SCHEMA_MIGRATION_PATHWAY_V2.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/SECTION2_STATUS_NEXT_STEPS_2026-04-02.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/SEEDERS.md` | Canonical/current | Canonical active seeder policy. |
| `docs/SERVICE_ATTENDANCE_DATA_MODEL_REPORT_2026-04-10.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/SERVICE_METRICS_REFRESH_SCHEDULING_2026-04-10.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/SERVICE_METRICS_SACRAMENTAL_MERGE_PLAN.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/SERVICE_MIGRATIONS.md` | Canonical/current | Canonical service migration consolidation reference. |
| `docs/STANDING_SUMMARY_SCHEDULING_TODO_2026-04-10.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/SUNDAY_ATTENDANCE_MARCH1_VERIFICATION_2026-04-10.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/SYSTEM_ADMINS_PAGE_WORKFLOW_2026-07-14.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/SYSTEM_ADMIN_SECURITY_CODE_REVIEW_2026-06-27.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/SYSTEM_SETTINGS_PLAN_2026-04-11.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/THEME_TOGGLE_CHARTJS_RECURSION_OPTIONS_REPORT_2026-04-04.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/TUTORIAL_INSTALL_FIRST_ORDINARY.md` | Canonical/current | Current operator tutorial for installing the first ordinary. |
| `docs/TUTORIAL_INVITE_AND_APPOINT_CLERGY.md` | Canonical/current | Current operator tutorial for clergy invitation, verification, and appointment. |
| `docs/UEID.md` | Raw source evidence | Raw upstream UEID directory capture retained for source-data traceability; use UEID_REFERENCE.md plus UEID.json/csv for interpretation and sync. |
| `docs/UEID_ALIAS_MERGE_BEFORE_AFTER_2026-04-05.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/UEID_REFERENCE.md` | Canonical/current | Canonical UEID authority, format, synchronization, and identifier-distinction reference. |
| `docs/USER_GUIDE_PORTAL_NON_PORTAL_PEOPLE_OPERATIONS.md` | Canonical/current | Current operator guide for portal/non-portal people operations. |
| `docs/USER_MANUAL.md` | Canonical/current | Current primary user manual. |
| `docs/USER_MANUAL_EN.md` | Canonical/current | Current English user manual. |
| `docs/USER_MANUAL_ES.md` | Canonical/current | Current Spanish user manual. |
| `docs/VICAR_CLERGY_MEMBERSHIP_PERMISSIONS_IMPACT_REPORT_2026-12-23.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |
| `docs/VISITOR_LIFECYCLE.md` | Canonical/current | Canonical visitor-to-member lifecycle reference. |
| `docs/WAVE5_FIXTURE_ALIGNMENT_REPORT.md` | Historical evidence | Point-in-time analysis, implementation evidence, drill evidence, or completed planning artifact retained for traceability; not active procedure. |

## Archived evidence

| Document | Disposition | Reason |
| --- | --- | --- |
| `docs/archive/security-audits/CLERGY_SECURITY_AUDIT.md` | Archived evidence | Completed module security-audit snapshot; not the active remediation tracker. |
| `docs/archive/security-audits/DIOCESE_SECURITY_AUDIT.md` | Archived evidence | Completed module security-audit snapshot; not the active remediation tracker. |
| `docs/archive/security-audits/FINANCE_SECURITY_AUDIT.md` | Archived evidence | Completed module security-audit snapshot; not the active remediation tracker. |
| `docs/archive/security-audits/PARISH_SECURITY_AUDIT.md` | Archived evidence | Completed module security-audit snapshot; not the active remediation tracker. |
| `docs/archive/security-audits/PROVINCE_SECURITY_AUDIT.md` | Archived evidence | Completed module security-audit snapshot; not the active remediation tracker. |
| `docs/archive/security-audits/VOLUNTEER_SECURITY_AUDIT.md` | Archived evidence | Completed module security-audit snapshot; not the active remediation tracker. |
| `docs/archive/security-audits/WORSHIP_SECURITY_AUDIT.md` | Archived evidence | Completed module security-audit snapshot; not the active remediation tracker. |
| `docs/archive/reference/EPISCOPAL_PAROCHIAL_REPORT_REFERENCE.md` | Archived evidence | Historical raw/reference material superseded by a canonical implementation contract. |
| `docs/archive/guest-era/GUEST_REGISTRATION_TO_GOOD_STANDING_DIAGRAMS_2026-04-11.md` | Archived evidence | Superseded guest-table-era lifecycle material retained only for historical traceability. |
| `docs/archive/guest-era/GUEST_REGISTRATION_TO_GOOD_STANDING_FLOW_REPORT_2026-04-11.md` | Archived evidence | Superseded guest-table-era lifecycle material retained only for historical traceability. |
| `docs/archive/guest-era/GUEST_TO_GOOD_STANDING_BOARD_DECK_5_SLIDES_2026-04-11.md` | Archived evidence | Superseded guest-table-era lifecycle material retained only for historical traceability. |
| `docs/archive/guest-era/USER_MEMBER_GUEST_FAMILY_HANDLING_INSTRUCTIONS.md` | Archived evidence | Superseded guest-table-era lifecycle material retained only for historical traceability. |

## Removed redundant artifacts in the v1.2.0 hygiene batch

| Document | Disposition | Reason |
| --- | --- | --- |
| `docs/CLERGY_DEANERY_AUTHORIZATION.md` | Removed redundant | Six-line redirect stub superseded by the ordinary and deanery authorization guides. |
| `docs/plan-actualStatusReport20260728.prompt.md` | Removed redundant | Implemented point-in-time prompt/status artifact with no active operational value. |
| `docs/plan-pendingProfileLifecycle.prompt.md` | Removed redundant | Implemented planning prompt artifact with no active operational value. |
| `docs/plan_for_Bug_Fixes_for_Onboarding_Visitor_Conversion_and_Role_Scoping.md` | Removed redundant | Implemented planning artifact with no active operational value. |

## Maintenance rule

Every new documentation file must be added to this index in the same pull request. A file may be promoted from historical evidence to canonical/current only after reconciling stale statements and naming the owning canonical domain. Archived or removed files must retain a disposition row here so future contributors do not reintroduce duplicates.
