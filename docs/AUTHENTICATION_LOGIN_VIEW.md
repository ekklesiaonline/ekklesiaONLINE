# Authentication Login View

Canonical reference for the application-owned Shield login screen. This document describes the durable implementation contract; it intentionally does **not** copy the template. The source of truth for markup is `app/Views/auth/login.php`.

## Ownership and boundaries

- `Config\Auth::$views['login']` selects `\App\Views\auth\login`; the template extends the configured auth layout.
- The template renders the login form and client-side affordances only. Credential verification, login-attempt recording, redirects, authentication actions, and session creation remain in Shield and the application's auth controllers/filters.
- Do not implement role, tenant, or dashboard branching in this template. Post-authentication landing paths belong to the canonical dashboard-scope resolution flow.
- Magic-link routes are integration boundaries, not template-owned behavior: `POST login/magic-link` and `GET login/verify-magic-link` are registered before Shield's defaults so the scoped controller controls sender identity, token verification, and deactivated-account handling.

## Required template contract

1. **Form and CSRF**
   - Post to `url_to('login')` and include `csrf_field()` inside the form.
   - Keep the email and password fields required, with labels bound to their inputs.
   - Preserve browser credential semantics: `type="email"`, `inputmode="email"`, `autocomplete="email"`, and `autocomplete="current-password"`.

2. **Output safety and localization**
   - Render user-facing copy through `lang('Auth.*')` and escape output with `esc()`.
   - Escape flash errors, validation errors, and success messages before rendering.
   - Use the `attr` escaping context for URLs, placeholders, and other attribute values.
   - Keep `Auth.showPassword` and `Auth.hidePassword` translations available for every supported locale.

3. **Shield feature flags**
   - Show remember-me only when `setting('Auth.sessionConfig')['allowRemembering']` is enabled.
   - Show the magic-link link only when `setting('Auth.allowMagicLinkLogins')` is enabled.
   - Show the registration link only when `setting('Auth.allowRegistration')` is enabled.
   - Do not replace these feature checks with hard-coded links; otherwise the template can advertise disabled authentication flows.

4. **Password visibility control**
   - Keep the control as `type="button"` so it never submits the form.
   - Toggle only the password input type, icon, localized `aria-label`, and `aria-pressed` state.
   - Do not copy the password into another field, log it, or add it to the URL or markup.

5. **Content Security Policy**
   - Any inline `<script>` or `<style>` added to the view must carry `{csp-script-nonce}` or `{csp-style-nonce}` as documented in `docs/CONTENT_SECURITY_POLICY.md`.
   - Prefer event listeners over inline event-handler attributes.

## Surrounding security controls

These controls are outside the template and must remain intact when the view changes:

- `loginRateLimit` covers `login`, `login/magic-link`, `login/verify-magic-link`, registration, password setup, auth actions, and device-verification endpoints.
- The configured login action is `ScopedEmail2FA`; whether a challenge is required depends on the configured audience.
- Device verification, forced password reset, registration gating, and concurrent-session tracking are global filter concerns and must not be bypassed by view changes.

## Focused verification

After changing the login template or its translations, run:

```bash
vendor/bin/phpunit --no-coverage tests/LoginViewTest.php
vendor/bin/phpunit --no-coverage tests/unit/ViewCspNonceCoverageTest.php
vendor/bin/phpunit --no-coverage tests/ContentSecurityPolicyTest.php
```

When changing authentication behavior beyond presentation, also run the full suite with `vendor/bin/phpunit --no-coverage` and manually verify login, magic-link, 2FA, device-verification, and forced-password-reset flows as applicable.
