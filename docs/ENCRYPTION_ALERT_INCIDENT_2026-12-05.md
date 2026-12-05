# Encryption Alert Incident Record — 2026-12-05 (live-fire tabletop)

Gate evidence for `ENCRYPTION_AT_REST_RELEASE_GATE.md` item **#10**. Filled
per the incident record template in `docs/ENCRYPTION_DECRYPT_FAILURE_ALERTING.md`
§3.5. This record **doubles as the §3 tabletop walkthrough**: the first
scheduled alert was a real production alert walked through the full playbook
loop (detect → scope → triage → remediate-verify → close).

```
Alert ID / signal / count / window:
  Subject: [ekklesiaONLINE] ENCRYPTION ALERT: decrypt failures (24)
  Findings: 12 events, dual-signaled — S1 monitor events=12 + S2 legacy
            log lines=12 (same events in both channels, per design)
  Window:   since 2026-12-04 17:36:23 UTC — first scheduled scan; the seeded
            checkpoint predated the rotation-drill incident
Detected by: email alert — first cron fire 2026-12-05 12:15:01 UTC
             (06:15 server-local), digest delivered to security.alertEmail
             (no-replay@ekklessia.online); cron output in
             writable/logs/encryption_audit_cron.log
Scope:
  All 12 failures in a single second — 2026-12-04 22:49:24 UTC.
  Zero failures before/after within the window; zero failures on 2026-12-05.
  Triggered by the post-swap validation runs (encryption:rotate /
  field-check / rehash-indexes dry-runs) during the broken-key window.
Root cause:
  Rotation-drill incident artifacts — encryption.previousKeys was empty
  during the Procedure A key swap (~22:30–22:52 UTC), orphaning all
  enc:v1: ciphertext until the old key was restored from
  .env.pre-rotation-20261204-163029. NOT new corruption; fully documented
  in docs/ENCRYPTION_KEY_ROTATION_DRILL_2026-12-04.md (Issue 1).
Action taken + verification:
  - encryption:field-check person 225 → 4/4 DECRYPT_OK + MATCH
  - profile 225 → DECRYPT_OK; ciphertext diff vs pre-swap dump proves
    post-swap writes are new-key envelopes
  - encryption:rotate --dry-run / encryption:rehash-indexes --dry-run
    → 0 decrypt-fail across all surfaces
  - zero "Failed to decrypt" lines after 22:52 UTC on 2026-12-04;
    zero on 2026-12-05 (verified post-alert)
Key rotation required: no — rotation was the drill itself; keys healthy
  (encryption.key sha256:c4ff98171fde active, previousKeys sha256:5546748ee5fd)
Data loss: none — decrypt fails closed; no plaintext exposure, no corrupted
  writes; all fields readable after previousKeys restoration
Follow-ups / bug tickets:
  - SOP pre-reload previousKeys verification gate — PR #131 (merged)
  - Drill report + gate #5 evidence — PR #132 (merged; gate #5 closed)
  - Observation (no action): the digest counts each signal separately, so a
    dual-signaled event reads as 2 findings (12 events → 24 findings).
    Operators should read S1≈S2 parity as dual-signaling, not doubled events.
Sign-off:  Ops Guelmy   Security Guelmy   Date 06/12/2026
```

## Verification facts (prod, confirmed 2026-12-05)

- Cron fired on schedule: `encryption_audit_cron.log` shows the 12:15:01 UTC
  run, window resolution, findings table, and `Alert digest sent` line.
- Checkpoint advanced: `writable/logs/encryption_audit.state`
  `1796405783 → 1796472902` — tomorrow's scan covers only new ground;
  the digest stays silent unless real failures occur.
- Recipient path confirmed live: `security.alertEmail` in prod `.env`
  received the digest — no test send needed.
