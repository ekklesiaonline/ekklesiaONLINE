# ekklesiaONLINE — Copilot entrypoint

`AGENTS.md` at the repository root is the canonical instruction set. Read it first.

Then consult, as relevant:

- `.agents/rules/*.md` — domain, security, authorization, view, and finance invariants
- `.agents/skills/<name>/SKILL.md` — workflow skills; load the matching skill when the task fits
- `docs/DOCUMENTATION_CANONICAL.md` — the canonical documentation index

Copilot-specific rules:

- Work only on a branch/PR for the assigned issue. Never push to `main`, merge, or deploy.
- Never read, print, or copy `.env*` (except `.env.example`), `AGENTS.local.md`,
  `.devin/config.local.json`, or production credential material.
- Never include real member/clergy PII in prompts, issues, PRs, or test fixtures.
- Do not change `.github/workflows/**`, `composer.json`, `composer.lock`, PHPUnit/PHPStan
  configuration, or security rules unless the issue explicitly requires it; call it out in the PR.
- Do not weaken tests, security controls, or assertions to make checks pass.
- Use `php spark` for CI4 scaffolding. Run `vendor/bin/phpstan analyse` and
  `vendor/bin/phpunit --no-coverage` (or the focused tests named in the issue) and report results.
- Follow `AGENTS.md` for architecture, scope, git workflow, and domain rules.
