# Encryption-at-Rest Performance Report — D3 Gate Item #8

Date: 2026-12-04
Gate item: `docs/ENCRYPTION_AT_REST_RELEASE_GATE.md` #8 — "Load/perf report with encryption enabled and SLO comparison; tests for missing key/corrupt ciphertext/invalid tag; safe user-facing error samples"
Deployed code: `7441374` on production (`ekklessia.online`, HostGator shared x86_64, PHP 8.5.13, MySQL 8)

## Method — no staging environment

Staging was cancelled by operator decision on 2026-12-04 (`docs/LAUNCH_READINESS.md`); production is the only deployed environment. Evidence was therefore gathered in place, off-peak (~23:00 AST), with read-only page timings and no load injection:

1. **Crypto microbenchmark** — `php spark encryption:benchmark` (new command, `app/Commands/EncryptionBenchmark.php`), 20,000 iterations per operation, run locally (macOS, PHP 8.5.11) and on production hardware.
2. **Page baseline** — `build/performance_baseline.sh` patched for Shield email-2FA (`TWO_FACTOR_CODE_CMD`) and scope-aware endpoint selection (`ENDPOINT_PATHS`); `REPEAT=5`; only endpoints returning HTTP 200 counted as page renders (scope redirects excluded).
3. **Error-path tests** — `tests/database/DataEncryptionAtRestTest.php`, 8 tests / 42 assertions covering tamper, missing key, corrupt ciphertext, and `previousKeys` rotation fallback.

## 1. Crypto microbenchmark

| Operation | Local (ops/sec, avg µs/op) | Prod (ops/sec, avg µs/op) |
|---|---:|---:|
| encrypt ~12-char phone | 69,735 / 14.34 µs | 77,527 / 12.90 µs |
| decrypt phone ciphertext | 62,198 / 16.08 µs | 78,754 / 12.70 µs |
| encrypt ~30-char email | 69,771 / 14.33 µs | 77,065 / 12.98 µs |
| decrypt email ciphertext | 57,023 / 17.54 µs | 77,250 / 12.94 µs |
| encrypt ~100-char address | 67,099 / 14.90 µs | 77,101 / 12.97 µs |
| decrypt address ciphertext | 64,941 / 15.40 µs | 78,880 / 12.68 µs |
| `phoneIndex` blind HMAC | 376,102 / 2.66 µs | 1,382,457 / 0.72 µs |
| `emailIndex` blind HMAC | 392,043 / 2.55 µs | 1,664,523 / 0.60 µs |

Production hardware is equal or faster than the dev machine on every operation. Cost is flat across plaintext sizes in the tested range (AES-256-CTR + HMAC-SHA512 envelope, ~80-byte overhead per value).

**Per-request bound:** the heaviest encrypted surface reachable in this baseline is `/members` (50-row directory) plus `/profile` — at most ~2–4 crypto ops per row plus a handful on the profile page. Worst case ≈ 200 ops × ~13 µs ≈ **2.6 ms**, i.e. < 1% of observed page times. Encryption adds no measurable latency at current scale.

## 2. Page baseline (production, off-peak, REPEAT=5)

Authenticated via real login flow (password → Shield email-2FA → session). Timings are full-stack `curl` `time_total` (DNS+TLS+app+render), not app-only.

**Province admin scope** (`provixadmin`, read-only parish data):

| Endpoint | HTTP | Avg ms | Min ms | Max ms |
|---|---:|---:|---:|---:|
| `/province/dashboard` | 200 | 327.99 | 309.16 | 346.98 |
| `/members?status=active&per_page=50` | 200 | 324.67 | 298.47 | 346.09 |
| `/profile` | 200 | 345.29 | 322.10 | 352.83 |

**Diocese admin scope** (`dradmin`):

| Endpoint | HTTP | Avg ms | Min ms | Max ms |
|---|---:|---:|---:|---:|
| `/diocese/dashboard` | 200 | 336.20 | 300.56 | 379.19 |
| `/chart-accounts` | 200 | 455.09 | 403.58 | 476.04 |
| `/liturgical-source` | 200 | 324.30 | 300.81 | 348.85 |

Out-of-scope endpoints returned 302 scope redirects (~200–225 ms — redirect cost only, excluded from page-render figures). An earlier exploratory run showed cold-start outliers up to ~1.1 s on first hit; warm repeats stayed ≤ 476 ms.

## 3. SLO comparison

SLOs from `docs/PERFORMANCE_GOVERNANCE_LOOP.md` (baseline SLAs):

| SLO | Target | Observed | Verdict |
|---|---|---|---|
| P95 key-dashboard page response | ≤ 800 ms (app-only, warm cache) | Avg 324–345 ms full-stack; worst single page avg 455 ms (`/chart-accounts`); max observed 476 ms | **Pass** — even doubling avg→P95 stays under 800 ms |
| Slow query threshold | > 300 ms flagged | No slow-query evidence in timings; encrypted-field lookups use blind indexes (`*_hash`), not ciphertext scans | **Pass** (no evidence of regression) |
| Mutation endpoint P95 | ≤ 500 ms | Not exercised (read-only baseline); encrypt cost ~13 µs is negligible vs any mutation path | **N/A — covered by microbenchmark bound** |
| P1 perf regressions before release | 0 unresolved | None identified | **Pass** |

## 4. Error-path validation (gate #8 second half)

- `DataEncryptionAtRestTest`: **8 tests, 42 assertions, all passing** — covers `enc:v1:` round-trip, tampered ciphertext (HMAC auth failure → null), missing/wrong key, corrupt envelope (bad Base64/empty payload), `previousKeys` decrypt fallback, blind-index determinism, and idempotent encrypt.
- Safe user-facing behavior proven in the #9 restore drill: a corrupt `enc:v1:` value renders as an **empty field** — no stack trace, no plaintext, no partial data (fails closed).
- Decrypt failures log `log_message('error', 'Failed to decrypt protected field')` — visible to the log-based monitoring specified in `docs/ENCRYPTION_DECRYPT_FAILURE_ALERTING.md` (item #10).

## 5. Limitations (stated honestly)

- **No load/concurrency testing** — single sequential client, REPEAT=5 per endpoint. Shared-hosting CPU steal produces occasional cold-start outliers (~1.1 s observed once); warm path is stable.
- **Avg-of-5 is not P95** — reported as avg/min/max; P95 inference is conservative (max observed still < 800 ms SLO).
- **Timings are full-stack**, not "app-only warm cache" as the SLO specifies — they include TLS + network + shared-hosting overhead, so they overstate app time; still pass.
- **Minimal production dataset** — `person` ≈ 6 rows at test time; does not represent post-launch data volume. Encryption cost scales linearly with rows rendered and is already bounded < 1%.
- **Admin scopes only** — parish-admin and member-portal pages (heaviest encrypted-field surfaces: profile edit, people directory detail) were not reachable with available accounts; their crypto cost is covered by the microbenchmark bound.
- **No A/B against unencrypted build** — encryption has no runtime toggle; overhead is bounded analytically from per-op cost instead.

## 6. Recommendation

**PASS with stated limitations.** Encryption-at-rest adds < ~3 ms worst-case per page at current scale — two orders of magnitude below the 800 ms dashboard SLO — and all decrypt failure paths fail closed with tests proving it. Re-run `build/performance_baseline.sh` (now 2FA-capable) during the first monthly governance review after launch when real data volume exists, and fold results into `docs/PERFORMANCE_GOVERNANCE_LOOP.md` trend tracking.
