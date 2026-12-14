# Encryption Key Rotation SOP — ekklesiaONLINE

**Status:** DRAFT for operator approval (launch-readiness D3 item #5).
Install/execute only after Security + Ops sign-off. Runbook owner: DevOps.

Applies to production (`ekklessia.online`, HostGator) and any environment
holding `encryption.key` / `encryption.blindIndexKey` in `.env`.

---

## 1. Key inventory — what rotates and what does not

| Material | Env var | Format | Consumers | Rotation mechanism |
|---|---|---|---|---|
| Data-encryption key | `encryption.key` | `hex2bin:` + 64 hex chars (32 bytes) | `DataEncryption::encrypt/decrypt` → all `enc:v1:` fields; raw `service('encrypter')` users (setting models, `parish_provider_credential`) | CI4 `encryption.previousKeys` fallback — **zero-downtime** |
| Blind-index key | `encryption.blindIndexKey` | same | `DataEncryption::blindIndex` → `phone_hash`/`email_hash` HMAC-SHA256 | **No fallback exists** — rotation requires re-hashing every index row |
| Shield auth secrets | — | password hashes, 2FA codes, sessions | Shield/`auth_identities` | **Unaffected** — does not use `encryption.key` (HMAC authenticator disabled) |
| Other `.env` secrets | `database.*`, Gmail OAuth, etc. | plaintext in `.env` | respective services | Out of scope — rotate per-service, not here |

`enc:v1:` ciphertext format: `enc:v1:` + base64(HMAC-SHA512 tag ‖ IV ‖ AES-256-CTR ciphertext).
The `v1` marker is static; key identity is not embedded — `previousKeys` is the
only versioning mechanism.

### Encrypted surfaces (rotation blast radius)

| Store | Mechanism | Fields |
|---|---|---|
| `profile` | `enc:v1:` + `phone_hash` | `phone`, `address`, `address_line_2` |
| `person` | `enc:v1:` + `phone_hash`/`email_hash` | `email`, `phone` |
| `donation` | `enc:v1:` | `amount` |
| `email_settings` / system settings | `enc:v1:` | credential values |
| Gmail OAuth token store | `enc:v1:` | refresh token |
| `parish_setting`, `diocese_setting`, `province_setting`, `organisation_setting` | raw `encrypter` (no prefix) | sensitive `value` rows |
| `parish_provider_credential` | raw `encrypter` → `varbinary` | `credential_value` |

---

## 2. Pre-rotation checklist (every drill and every real rotation)

- [ ] Full DB backup: `sh build/backup_database.sh` on prod; confirm `.sql.gz` exists and is non-trivial size.
- [ ] Decrypt-health baseline — every ciphertext surface must pass **before** touching keys:
  ```bash
  cd ~/ekklesia
  PHP=/opt/cpanel/ea-php85/root/usr/bin/php
  $PHP spark encryption:field-check person 225 email,phone,phone_hash,email_hash
  $PHP spark encryption:field-check profile 225 phone,phone_hash,address,address_line_2
  ```
  (Extend to additional known rows as data grows; exit code must be 0.)
- [ ] Record key *identity* without exposing material: `sha256sum` of the decoded key bytes, first 12 hex chars only, into the drill report.
- [ ] Confirm `encryption.previousKeys` is currently unset/empty in `.env`.
- [ ] Schedule: low-traffic window. Maintenance mode NOT required for Procedure A (previousKeys makes it backward-compatible), but recommended for Procedure B.
- [ ] Have rollback `.env` copy: `cp .env .env.pre-rotation-$(date +%Y%m%d%H%M)` (stays on server, mode 600).

---

## 3. Procedure A — routine `encryption.key` rotation (zero-downtime)

Uses CI4's built-in `previousKeys` fallback: writes always use the current
key; decrypt tries current, then previous keys in order.

1. **Generate** two fresh 32-byte keys (do NOT reuse old material):
   ```bash
   openssl rand -hex 32   # run twice → NEW_KEY, and keep for blindIndexKey if doing B later
   ```
2. **Edit `.env`** (mode stays `0600`):
   ```
   encryption.key = hex2bin:<NEW_KEY_HEX>
   encryption.previousKeys = hex2bin:<OLD_KEY_HEX>
   ```
   Leave `encryption.blindIndexKey` **unchanged** — it is independent; rotating
   it is Procedure B only.

   **Gate — verify `.env` before reload.** Both lines must be non-empty:
   `encryption.key` holds the NEW key and `encryption.previousKeys` holds the
   OLD key. Check without exposing material:
   ```bash
   grep -nE '^encryption\.(key|previousKeys)' .env | sed 's/=.*/= <set>/'
   # previousKeys must NOT be empty — an empty value orphans every existing
   # ciphertext and all enc:v1: fields fail closed until it is restored.
   # (Observed on the 2026-12-04 drill: a swap that dropped previousKeys took
   # ~20 min to detect; member contact fields rendered blank meanwhile.)
   ```
   Also confirm the two values differ — pasting the same key into both is a
   no-op rotation that looks successful but changes nothing.
3. **Reload**: `php spark cache:clear` (env is read per request; PHP-FPM/lsapi
   picks up `.env` on next request — no restart needed on this host, but
   verify with a health check).
4. **Validate** (see §6): all `encryption:field-check` samples → `DECRYPT_OK`
   + hash `MATCH`; one profile save round-trip; one login.
5. **Lazy re-encrypt window**: old `enc:v1:` values keep decrypting via
   `previousKeys` and are re-encrypted under the new key on their next write.
   For **routine** rotation this window may stay open **indefinitely** —
   there is no expiry.
6. **Optional batch re-encrypt** (hardening, closes the window): run the
   re-encryption pass in §5, then remove the old key from `previousKeys`.
7. **Finalize**: once all rows are verified re-encrypted (or you accept lazy
   re-encrypt as the steady state), delete the old key from
   `encryption.previousKeys`. **Do not remove it before validation** —
   removal orphans every not-yet-rewritten ciphertext.

> **⚠ Suspected key exposure — Procedure A alone is NOT sufficient.**
> Keeping the exposed key in `previousKeys` leaves every unchanged
> ciphertext decryptable by anyone holding that key + a DB dump. If
> `encryption.key` exposure is suspected, follow **§3a (compromise
> rotation)** instead — the lazy window becomes a *bounded residual
> risk* with a hard deadline, not an acceptable steady state.

**Rollback:** restore `.env.pre-rotation-*` (or move the new key into
`previousKeys` and restore the old as `encryption.key`). Trivial at any
point while the old key remains in `previousKeys`.

---

## 3a. Procedure A-IR — compromise-driven `encryption.key` rotation

Use when `encryption.key` may have been exposed (`.env` leak, host
compromise, departed personnel with access). Goal: **no ciphertext may
remain decryptable under the exposed key once the procedure completes.**

**Step 0 — Containment first; the exposure vector decides the sequence:**

- **DB-only exposure** (dump/backup leak, SQLi exfil, `.env` file read
  without ongoing host access): proceed directly to step 1 — the new
  `.env` key cannot be re-read by the attacker.
- **Suspected host compromise** (intruder may retain shell/cPanel/`.env`
  read access): **do not rotate on the live host.** An attacker with
  host access reads the *new* `.env` just as easily — rotation there
  protects nothing, including new writes. Contain first: revoke SSH
  keys + cPanel users, enable maintenance mode, and either rebuild the
  account or migrate to clean hosting. On the **clean environment**,
  configure `.env` with the fresh `encryption.key` **and** the exposed
  key in `encryption.previousKeys` **before restoring the database** —
  restored ciphertext still needs the old key to decrypt, and
  `encryption:rotate` cannot rewrite what it cannot read. Then restore
  data, run Procedure A's reload + validation (steps 3–4), and continue
  at step 2 below. Remove the exposed key from the clean `.env` only
  after step 4 verifies re-encryption is complete.
- **Credential revocation is part of containment, not a follow-up:**
  the stolen `.env` also contains the **database password** — if the
  recovery reuses the same DB account, the attacker keeps data access
  even after the host is clean. Before the restored app goes live:
  change the DB user's password and put the **new** credentials in the
  clean `.env` (never restore the old ones). Same for every other
  `.env` secret (Gmail OAuth, SMTP creds): rotate them in the same
  incident — they are out of this SOP's scope but not optional.

1. **Rotate** per Procedure A steps 1–4 (new `encryption.key`,
   exposed key into `previousKeys`). On the host-compromise path this
   configuration was already written in step 0 before the restore —
   steps 3–4 (reload + validation) are re-run post-restore. New writes
   are safe immediately **only if step 0 confirmed the host is
   contained** — on a live compromised host the new key is exposed the
   moment it is written.
2. **Assess blast radius:** count rows still holding old-key ciphertext —
   every `enc:v1:`/raw-encrypter surface in §1 not yet rewritten. The
   exposure window ends only when this count reaches zero.
3. **Batch re-encrypt — MANDATORY, not optional:** run
   `php spark encryption:rotate` (§5) until every surface reports
   `rows_reencrypted_under_new_key = total_rows`. Until this tool exists,
   exposure response is **blocked** — escalate; do not declare the
   incident closed on a Procedure-A-only rotation.
4. **Verify zero old-key residue:** re-run `encryption:rotate` (idempotent)
   → 0 rows changed; `encryption:field-check` → all `DECRYPT_OK`/`MATCH`.
5. **Remove the exposed key** from `encryption.previousKeys` only after
   step 4 passes. This is the step that actually retires the exposed key
   **for live data** — see step 6 for retained backups.
6. **Backup blast radius — do not skip:** `build/backup_database.sh`
   retains dumps for `backup.retentionDays` (default 30). Every dump
   predating the rotation still contains old-key ciphertext — anyone
   holding the exposed key + such a dump decrypts those records
   **after** step 5. On confirmed exposure:
   - Enumerate retained dumps (`ls -la` the backup dir; check whether
     any are synced off-host — B2 or otherwise — and treat those copies
     identically).
   - **Purge all pre-rotation dumps** (`find <backup_dir> -name
     '*_<rotation-date>*.sql.gz'` … safer: delete every dump older than
     the rotation timestamp) unless Security explicitly accepts the
     retention window as residual risk.
   - Record in the incident record: which backup artifacts were purged,
     which (if any) were retained and why, and their exposure status.
   - Note: data already copied off-host **cannot** be un-leaked — old
     backups are permanently compromised-material; the incident record
     must say so for impact assessment.
7. **Record the exposure window** (first suspected exposure → step-5
   completion) in the incident record; ciphertext written before the
   window must be treated as compromised-material for impact assessment.

**Residual risk while the window is open:** unchanged ciphertext +
exposed key = decryptable. Mitigate by completing step 3–5 promptly;
the dataset is small (single-digit `person` rows at launch) so the pass
is minutes, not hours.

---

## 4. Procedure B — `encryption.blindIndexKey` rotation (heavy)

Blind indexes are unsalted-keyed HMACs with **no version fallback** — every
`phone_hash`/`email_hash` must be recomputed in the same maintenance window.

**Prerequisite tooling (must exist before first drill):**
`php spark encryption:rehash-indexes` — iterates `profile`, `person` (and any
future `*_hash` table), decrypts each contact field, recomputes
`DataEncryption::phoneIndex/emailIndex` under the new key, updates the hash
column. ~150 lines; build + test before scheduling this procedure.

Steps:
1. Maintenance mode ON: `php spark system:maintenance on`.
2. Backup (§2).
3. Update `.env`: `encryption.blindIndexKey = hex2bin:<NEW>`; `encryption.key`
   may stay or rotate per Procedure A in the same window.
4. Run `php spark encryption:rehash-indexes` — must complete inside the window.
5. Validate: `encryption:field-check` on every known contact row → `MATCH`.
6. Maintenance OFF (`php spark system:maintenance off`); spot-check a phone/email search in the UI.

**Rollback:** restore `.env` backup AND restore the `*_hash` columns from the
pre-rotation dump (hashes cannot be "un-rehashed" — they are one-way).

---

## 5. Batch re-encryption (`encryption:rotate`)

Required for correctness under Procedure A-IR (§3a); optional hardening
for routine Procedure A. `previousKeys` covers old ciphertexts
indefinitely for routine rotation — but **not** as an incident-response
end-state, because the exposed key must be retired, not merely bypassed.

Build `php spark encryption:rotate`:

For each `enc:v1:`/raw-encrypter field listed in §1: read row →
`DataEncryption::decrypt` (previousKeys resolves old key) →
`DataEncryption::encrypt` (new key) → write back **only if the ciphertext
changed**. Idempotent; safe to re-run; log per-table counts via
`MonitoringService` (`encryption.rotate.*` events). Skip `*_hash` columns —
indexes are plaintext-keyed HMACs, not ciphertext.

---

## 6. Validation checklist (post-rotation, every procedure)

- [ ] `encryption:field-check` on ≥1 row per encrypted table → all `DECRYPT_OK`, indexes `MATCH`
- [ ] `encryption.previousKeys` still holds the old key while the lazy window is open (empty/missing = every not-yet-rewritten ciphertext is orphaned)
- [ ] UI round-trip: edit + save own profile phone/address → re-check → still `DECRYPT_OK`
- [ ] Login smoke: admin login completes (proves Shield path unaffected)
- [ ] One donation read (amount decrypts for authorized viewer)
- [ ] `writable/logs/` shows zero new `Failed to decrypt` entries post-change
- [ ] Record results in the drill report (§7)

---

## 7. Drill report template (attach to gate evidence #5)

```
Date / Operator:
Procedure run:        A (routine) | A-IR (compromise) | B (blindIndexKey)
encryption.key before→after:   sha256:<12hex> → sha256:<12hex>
blindIndexKey rotated:  yes/no
Backup artifact:      <filename + size>
Field-check results:  <per-table DECRYPT_OK/MATCH counts>
UI round-trip:        pass/fail
Login smoke:          pass/fail
New-write ciphertext: verified under new key?  yes/no/how
Lazy window status:   open (previousKeys=<old>) | closed (old key removed)
Pre-rotation backups: purged <n> | retained <n> (reason) | off-host copies: yes/no
Re-encrypt pass:      n/a | rows updated per table
Rollback tested:      yes/no — outcome
Issues found:
Sign-off: Security ___  Ops ___  Date ___
```

---

## 8. Schedule recommendation

- **Procedure A:** quarterly, or immediately on suspected key exposure,
  personnel with `.env` access departing, or hosting migration.
  Suspected exposure escalates to **Procedure A-IR (§3a)** — batch
  re-encryption is mandatory and the exposed key must be removed from
  `previousKeys` before the incident can be declared closed.
- **`blindIndexKey` exposure** is a distinct incident: an exposed index
  key lets an attacker confirm guessed phone/email values offline.
  Response is Procedure B (rehash all `*_hash` under a new key) on an
  expedited window — there is no fallback, so old indexes must be
  recomputed, not merely bypassed.
- **Procedure B:** only when `encryption:rehash-indexes` exists AND a
  maintenance window is approved; otherwise defer — blind-index rotation is
  not time-critical (indexes are lookup aids, not confidentiality controls).
- Both procedures count as the gate #5 "drill" once executed once end-to-end
  with a filled report.
