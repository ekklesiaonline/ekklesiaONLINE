# Encryption Key Rotation Drill Report — 2026-12-04

Gate evidence for `ENCRYPTION_AT_REST_RELEASE_GATE.md` item **#5** (key
rotation runbook tested end-to-end). Follows the template in
`docs/ENCRYPTION_KEY_ROTATION_SOP.md` §7.

```
Date / Operator:        2026-12-04 / Juan RosariodelaCruz (operator)
Procedure run:          A (routine encryption.key rotation, zero-downtime via previousKeys)

encryption.key before→after:   sha256:5546748ee5fd → sha256:c4ff98171fde
blindIndexKey rotated:  no (unchanged — Procedure A only; independent key)

Backup artifacts:
  DB dump:    writable/backups/zhvdeqte_ekklesiaonline_20261204_163030.sql.gz (368 KiB, taken pre-swap)
  .env:       .env.pre-rotation-20261204-163029 (4.6 KiB, mode 600, on-host only)
              .env.mid-rotation-20261204-165023 (broken-state snapshot taken during incident recovery)

Field-check results (post-recovery verification):
  person 225:  email, phone, phone_hash, email_hash → 4/4 DECRYPT_OK + MATCH
  encryption:rotate --dry-run:        6 encrypted values, 3 would-rewrite, 0 decrypt-fail
  encryption:rehash-indexes --dry-run: 7 rows, 0 decrypt-fail, indexes unchanged

UI round-trip:        PENDING — §6 browser checks not yet executed at draft time
Login smoke:          PENDING
New-write ciphertext: PENDING (depends on profile round-trip)

Lazy window status:   OPEN — previousKeys holds old key sha256:5546748ee5fd
                      (accepted steady state per SOP §3 step 5; encryption:rotate
                      available for optional hardening pass)

Pre-rotation backups: retained on-host (.env.pre-rotation-*, .sql.gz); off-host copies: no
Re-encrypt pass:      n/a — lazy re-encrypt accepted; batch pass deferred
Rollback tested:      PARTIAL — previousKeys restoration verified decryption
                      recovery (~20 min); full .env restore not exercised

Issues found:
  1. INCIDENT (resolved): the .env swap set the new encryption.key but left
     encryption.previousKeys EMPTY — old key was dropped rather than moved.
     All enc:v1: ciphertext failed closed ~22:30–22:52 UTC; member contact
     fields rendered blank. Detected by post-swap validation (rotate dry-run
     showed 6 decrypt-fail vs 0 expected). Healed by extracting the old key
     from .env.pre-rotation-* into previousKeys + cache:clear; zero decrypt
     failures logged after 22:52 UTC. ~12 incident decrypt-failure log lines
     on 2026-12-04 (plus 2 pre-existing unrelated failures at 00:34/01:08 UTC —
     known corrupt-row class from the person.phone VARCHAR(50) truncation bug).
     Root cause: manual .env edit with no pre-reload verification gate.
     Corrective action: pre-reload gate added to SOP Procedure A step 2 +
     §6 checklist item (PR #131).
  2. Drill-report lesson: key fingerprints must strip surrounding quotes when
     hashing .env values — single-quoted hex2bin values initially produced a
     bogus empty-sha fingerprint during validation.

Sign-off:  Security ___   Ops ___   Date ___
```

## Post-drill state

- Prod `.env`: `encryption.key` = new key, `encryption.previousKeys` = old key,
  `encryption.blindIndexKey` unchanged; file mode `0600`.
- `writable/logs/encryption_audit.state` seeded (epoch 1796405783); daily
  `encryption:audit --email` cron installed for 06:15 server-local.
- `security.alertEmail = no-replay@ekklessia.online` configured in prod `.env`.
- Outstanding before gate #5 can close: §6 UI checks (profile round-trip,
  login smoke, donation read), Security + Ops sign-off above.
