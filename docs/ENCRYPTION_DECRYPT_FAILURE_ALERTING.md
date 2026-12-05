# Decrypt-Failure Alerting & Incident Playbook — ekklesiaONLINE

**Status:** DRAFT for operator approval (launch-readiness D3 item #10).
Covers alerting for decryption failures and key-access anomalies, plus the
incident response playbook. Gate requirement: alerts for key/decrypt
failures, monitoring evidence, incident playbook, evidence bundle.

---

## 1. Current state (as of 2026-12-04)

- `DataEncryption::decrypt()` catches every failure →
  `log_message('error', 'Failed to decrypt protected field: {message}')` →
  returns `null`. **This is the only signal today** — no alert, no counter,
  no dashboard.
- Prod log inspection (#6) found **zero** decrypt failures in ~10 days of
  logs — the failure path is real but has never fired in anger.
- `MonitoringService` exists: structured JSON events →
  `log_message('MONITOR …')` + `writable/logs/monitoring-YYYY-MM-DD.log`,
  gated by `monitoring.enabled` (default true), sensitive-key sanitization
  built in. **This is the intended hook for decrypt-failure telemetry.**
- `encryption:field-check` spark command (PR #124) verifies any row's
  `enc:v1:` fields decrypt and `*_hash` blind indexes match — the primary
  diagnostic tool for scoping an incident.
- Email alerting channel: `EmailScopeService::systemMailer()` → system Gmail
  OAuth account (deliverability hardened per `docs/EMAIL_DELIVERABILITY.md`).

## 2. Alerting design (shared-hosting feasible)

No external APM exists on HostGator — alerting is **log-based + email**, same
pattern as the cron jobs in `docs/CRON_SCHEDULE.md`.

### Signal inventory

| # | Signal | Source | Threshold | Severity |
|---|---|---|---|---|
| S1 | Decrypt failure | `DataEncryption::decrypt` catch → new `MONITOR encryption.decrypt_failure` event (Implementation T1) | **any occurrence** | HIGH — ciphertext that can't verify may mean wrong key, corruption, or tampering |
| S2 | Decrypt failure (legacy path) | `log-*.log` grep `Failed to decrypt protected field` | >0 in trailing 24 h | HIGH (backstop until T1 lands) |
| S3 | Blind-index mismatch | `encryption:field-check` non-zero exit | any `MISMATCH`/`MISSING` | MEDIUM — index drift breaks search, not confidentiality |
| S4 | Key-access anomaly | `last -i` / cPanel login audit | SSH login from unknown IP | HIGH — potential key exposure (ties to D3 #3 `.env`-as-KMS limitation) |
| S5 | Audit sweep | weekly `encryption:field-check` over all rows with `enc:v1:` values | any `DECRYPT_FAIL` | MEDIUM — catches corruption before users do |

### Implementation tickets (build before sign-off)

| ID | Work item | Effort | Notes |
|---|---|---|---|
| T1 | Emit `monitoring()->log('encryption.decrypt_failure', ['table'=>…,'column'=>…])` inside `DataEncryption::decrypt` catch — requires threading table/column context; minimal viable version logs the exception message only (no field names — they're not knowable at that layer) | ~10 lines | Context limitation documented; the log line + timestamp is enough to scope via DB queries |
| T2 | `php spark encryption:audit` command: scans trailing-24 h `monitoring-*.log` + `log-*.log` for S1/S2 patterns, counts by day, exits non-zero on findings; `--email` flag sends digest via `systemMailer()` to ops alias | ~120 lines | Reuses `encryption:field-check` for S5 row sweeps |
| T3 | Cron line (add to `docs/CRON_SCHEDULE.md`): daily 06:15 `encryption:audit --email` → `writable/logs/encryption_audit_cron.log` | 1 line | Follows existing wrapper conventions (`PHP_BIN` inline) |
| T4 | Ops alias mailbox + `system_settings` row for alert recipient (e.g. `security.alert_email`) | config | Decide recipient: operator mailbox vs role alias |
| T5 | *(optional, post-launch)* systemadmin-only `/system/encryption-health` page: last-7-day failure counts, field-check summary, key fingerprint (sha256 prefix, never key material) | ~1 day | Satisfies "dashboard" evidence visually; not required for alerting function |

### Alert message contract

Subject: `[ekklesiaONLINE] ENCRYPTION ALERT: <signal> (<count>)`
Body: signal, count, window, first/last occurrence timestamps, affected
log file paths, pointer to this playbook. **Never include ciphertext,
plaintext, keys, or row data** — identifiers only (table/column names,
row counts).

## 3. Incident playbook — decrypt failure fires

### 3.1 Detect & acknowledge (0–15 min)

1. Alert email received → note signal ID, count, window.
2. Pull the raw log lines:
   ```bash
   ssh HOSTGATOR_SSH
   cd ~/ekklesia/writable/logs
   grep -h "Failed to decrypt\|encryption.decrypt_failure" log-$(date +%F).log monitoring-$(date +%F).log | tail -50
   ```
3. Check whether it correlates with a known event: deployment, migration,
   `.env` edit, key rotation drill, restore, bulk import.

### 3.2 Scope (15–60 min)

4. Identify affected fields — the log message doesn't carry column names;
   sweep candidates:
   ```bash
   PHP=/opt/cpanel/ea-php85/root/usr/bin/php
   $PHP spark encryption:field-check person 225 email,phone,phone_hash,email_hash
   $PHP spark encryption:field-check profile 225 phone,phone_hash,address,address_line_2
   # extend to other known rows / tables (donation.amount, settings values)
   ```
5. Quantify: how many rows fail? A single row = data corruption; many rows
   across tables = **key problem** (wrong/missing `encryption.key`).

### 3.3 Triage decision tree

| Finding | Likely cause | Action |
|---|---|---|
| All/swept rows fail, started after `.env`/deploy change | Wrong or missing `encryption.key` | Restore previous `.env` (pre-change backup or `previousKeys` entry); verify `hex2bin:` format intact |
| Single/few rows fail, no env change | Corrupt/truncated ciphertext (e.g., the `VARCHAR(50)` class of bug — see #124) | Re-enter value via UI; file bug against write path; check column widths |
| Failures coincide with restore/backup event | Restored dump + wrong key pairing | Re-run restore with correct `.env`; verify per #9 drill procedure |
| `phone_hash`/`email_hash` MISMATCH but ciphertext OK | blindIndexKey drift or legacy sha256 fallback rows | Expected for pre-key rows; rehash only if policy requires (see Rotation SOP §4) |
| Unknown IP in `last -i` near alert time | Possible key/host compromise | **Escalate immediately** — treat `.env` + DB as exposed; rotate `encryption.key` + `blindIndexKey` + DB password per SOP; notify Security |

### 3.4 Remediate & verify

6. Apply the matching action above; re-run `encryption:field-check` until
   clean; confirm UI shows the field correctly.
7. If key material may be compromised: full Procedure A **and** B rotation
   (`docs/ENCRYPTION_KEY_ROTATION_SOP.md`), DB password rotation, review
   `last -i`/cPanel access logs for the exposure window.
8. Close the loop: fill the incident record below; attach to gate evidence.

### 3.5 Incident record template

```
Alert ID / signal / count / window:
Detected by: (email alert | manual log review | field-check sweep)
Scope: tables/rows affected, first/last failure timestamps
Root cause:
Action taken + verification (field-check output, UI check):
Key rotation required: yes/no — procedure + drill ref:
Data loss: none | <description + restore source>
Follow-ups / bug tickets:
Sign-off: Ops ___ Security ___ Date ___
```

## 4. Evidence bundle mapping (gate #10 checklist)

| Gate asks for | Where it lands |
|---|---|
| Alerts for key access/decrypt failures | T1–T4 above + this doc §2 |
| Dashboard screenshots | T5 health page (or cron-log evidence until built) |
| Incident playbook | §3 of this doc |
| Evidence bundle | this doc + `ENCRYPTION_KEY_ROTATION_SOP.md` + gate Evidence Register rows #5/#10 + drill/incident records |

## 5. Sign-off checklist before closing gate #10

- [x] T1 merged (decrypt failures emit MONITOR events) — PR #130
- [x] T2 command exists and `--email` path tested once manually — tested on prod 2026-12-04
- [x] T3 cron line installed; first scheduled run confirmed in cron log — fired 2026-12-05 12:15:01 UTC, `encryption_audit_cron.log`; checkpoint advanced `1796405783 → 1796472902`
- [x] T4 ops alias confirmed receiving test alert — real alert delivered to `security.alertEmail` on the first scheduled fire (2026-12-05)
- [x] One tabletop walkthrough of §3 completed (record in incident template) — live-fire: first scheduled alert walked through the full playbook loop, `docs/ENCRYPTION_ALERT_INCIDENT_2026-12-05.md`
- [x] This doc + rotation SOP attached to gate evidence; Security + Ops sign-off — signed in `docs/ENCRYPTION_ALERT_INCIDENT_2026-12-05.md` (Ops/Security Guelmy, 06/12/2026)
