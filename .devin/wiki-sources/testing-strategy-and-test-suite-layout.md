# Current Test Suite Layout and Verified Result

Generated reference for DeepWiki steering on 2026-12-13 after running the canonical command in this repository. Use these exact measured facts on the Testing Strategy and Test Suite Layout page; do not repeat the stale 640-test figure from `AGENTS.md`.

## Canonical invocation

- Run `vendor/bin/phpunit --no-coverage`.
- Do not run `php spark test`; this project does not provide that command (`AGENTS.md:23-24`).
- Composer exposes `composer test` as `phpunit --no-coverage` (`composer.json:58-65`), but the repository rule names the direct vendor-binary invocation.

## Verified current result

`vendor/bin/phpunit --no-coverage` completed with exit code 0:

- Tests: 1,617
- Assertions: 29,388
- Skipped: 20
- Runtime: 1 minute 35.586 seconds
- Memory: 301.00 MB

The test environment printed `sh: 1: /usr/sbin/sendmail: not found` during the run, but the suite still exited successfully. Treat that as an environment caveat, not a failing test.

## File layout measured on 2026-12-13

- 225 total `*Test.php` files.
- 24 root-level feature/security tests directly under `tests/`.
- 102 database tests under `tests/database/`.
- 85 unit tests under `tests/unit/`.
- 13 app-layer tests under `tests/app/`: 3 controllers, 3 filters, 1 model, 6 services.
- 1 session test under `tests/session/`.
- `tests/_support/` contains 9 support PHP files and no `*Test.php` files.
- `phpunit.xml.dist` uses `tests/bootstrap.php`, the `Tests\Support\CanonicalSchemaExtension`, and the `./tests` suite directory.
