<?php
$request = service('request');
$activeLocale = strtolower((string) ($request->getLocale() ?: config('App')->defaultLocale));
if (!in_array($activeLocale, ['en', 'es', 'fr'], true)) {
    $activeLocale = 'en';
}
$localeMap = [
    'en' => ['label' => 'EN', 'name' => 'English'],
    'es' => ['label' => 'ES', 'name' => 'Español'],
    'fr' => ['label' => 'FR', 'name' => 'Français'],
];
$queryString = (string) $request->getServer('QUERY_STRING');
$returnUrl   = current_url() . ($queryString !== '' ? ('?' . $queryString) : '');
?>
<!doctype html>
<html lang="<?= esc($activeLocale, 'attr') ?>" data-bs-theme="light">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <meta name="color-scheme" content="light dark">
    <meta name="csrf-token" content="<?= csrf_hash() ?>">
    <meta name="csrf-header" content="X-CSRF-TOKEN">
    <script {csp-script-nonce}>
        (function () {
            var storageKey = 'ekklesiaONLINE-theme';
            var colorSchemeMeta = document.querySelector('meta[name="color-scheme"]');
            var savedTheme = null;

            try {
                savedTheme = localStorage.getItem(storageKey);
            } catch (error) {
                savedTheme = null;
            }

            if (savedTheme === 'dark' || savedTheme === 'light') {
                if (colorSchemeMeta) {
                    colorSchemeMeta.content = savedTheme;
                }
                document.documentElement.setAttribute('data-bs-theme', savedTheme);
            } else {
                var preferredTheme = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches
                    ? 'dark'
                    : 'light';
                document.documentElement.setAttribute('data-bs-theme', preferredTheme);
            }
        }());
    </script>

    <title><?= $this->renderSection('title') ?></title>
    <link rel="icon" type="image/png" href="<?= esc(base_url('assets/images/brand/eo-mark-dark.png'), 'attr') ?>">

    <!-- Bootstrap core CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= esc(base_url('assets/css/ui-utilities.css'), 'attr') ?>">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <!-- SweetAlert2 -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <script {csp-script-nonce} src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.js"></script>

    <style {csp-style-nonce}>
        :root {
            color-scheme: light dark;
            --app-body-bg: #f1f5f9;
            --app-main-bg: #f8f9fa;
            --app-surface: #ffffff;
            --app-surface-muted: #f8f9fa;
            --app-border: rgba(15, 23, 42, 0.08);
            --app-shadow: 0 0.125rem 0.25rem rgba(0, 0, 0, 0.075);
            --app-sidebar-bg: linear-gradient(180deg, #2c3e50 0%, #34495e 100%);
            --app-topbar-bg: rgba(255, 255, 255, 0.9);
        }

        @media (prefers-color-scheme: dark) {
            :root {
                --app-body-bg: #0b1220;
                --app-main-bg: #111827;
                --app-surface: #182233;
                --app-surface-muted: #1f2937;
                --app-border: rgba(148, 163, 184, 0.18);
                --app-shadow: 0 0.5rem 1.25rem rgba(0, 0, 0, 0.28);
                --app-sidebar-bg: linear-gradient(180deg, #0f172a 0%, #172033 100%);
                --app-topbar-bg: rgba(24, 34, 51, 0.92);
            }
        }

        :root:has(> head > meta[name="color-scheme"][content="dark"]) {
            color-scheme: dark;
        }

        :root:has(> head > meta[name="color-scheme"][content="light"]) {
            color-scheme: light;
        }

        [data-bs-theme="light"] {
            color-scheme: light;
            --app-body-bg: #f1f5f9;
            --app-main-bg: #f8f9fa;
            --app-surface: #ffffff;
            --app-surface-muted: #f8f9fa;
            --app-border: rgba(15, 23, 42, 0.08);
            --app-shadow: 0 0.125rem 0.25rem rgba(0, 0, 0, 0.075);
            --app-sidebar-bg: linear-gradient(180deg, #2c3e50 0%, #34495e 100%);
            --app-topbar-bg: rgba(255, 255, 255, 0.9);
        }

        [data-bs-theme="dark"] {
            color-scheme: dark;
            --app-body-bg: #0b1220;
            --app-main-bg: #111827;
            --app-surface: #182233;
            --app-surface-muted: #1f2937;
            --app-border: rgba(148, 163, 184, 0.18);
            --app-shadow: 0 0.5rem 1.25rem rgba(0, 0, 0, 0.28);
            --app-sidebar-bg: linear-gradient(180deg, #0f172a 0%, #172033 100%);
            --app-topbar-bg: rgba(24, 34, 51, 0.92);
        }

        body {
            font-family: system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            background-color: var(--app-main-bg);
        }

        .public-header {
            position: relative;
            z-index: 1030;
            background-color: var(--app-topbar-bg);
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
            border-color: var(--app-border) !important;
        }

        .public-header .dropdown-menu {
            z-index: 1040;
        }

        .public-brand-mark {
            width: 2rem;
            height: 2rem;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .public-brand-logo {
            width: 2rem;
            height: 2rem;
            display: block;
            object-fit: contain;
        }

        .public-brand-logo-dark-mode {
            display: none;
        }

        [data-bs-theme="dark"] .public-brand-logo-light-mode {
            display: none;
        }

        [data-bs-theme="dark"] .public-brand-logo-dark-mode {
            display: block;
        }

        .public-icon-btn {
            width: 2rem;
            height: 2rem;
            padding: 0;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }

        .public-footer {
            background-color: var(--app-surface);
            border-color: var(--app-border) !important;
        }

        .public-footer-link:hover {
            color: var(--bs-body-color) !important;
        }

        .auth-card-public {
            border-radius: 1rem;
            background-color: var(--app-surface);
            border-color: var(--app-border);
            box-shadow: var(--app-shadow);
        }

        .auth-brand-bar {
            background: var(--app-sidebar-bg);
            color: #ffffff;
            border-top-left-radius: calc(1rem - 1px);
            border-top-right-radius: calc(1rem - 1px);
        }

        .auth-card-footer {
            border-bottom-left-radius: calc(1rem - 1px);
            border-bottom-right-radius: calc(1rem - 1px);
        }

        .auth-brand-bar-subtitle {
            color: rgba(255, 255, 255, 0.8);
        }

        .auth-card-footer,
        .auth-step-strip {
            background-color: var(--app-surface-muted);
            border-color: var(--app-border) !important;
        }

        .auth-info-callout {
            background-color: var(--app-surface-muted);
            border: 1px solid var(--app-border);
            border-left: 4px solid #0dcaf0;
        }

        .auth-login-card {
            max-width: 28.75rem;
        }

        .auth-register-card {
            max-width: 38.75rem;
        }
    </style>

    <?= $this->renderSection('pageStyles') ?>
</head>

<body class="min-vh-100 d-flex flex-column">
    <header class="public-header flex-shrink-0 border-bottom py-2">
        <div class="container">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                <a href="<?= esc(base_url(), 'attr') ?>" class="d-inline-flex align-items-center gap-2 text-decoration-none text-body fw-semibold">
                    <span class="public-brand-mark">
                        <img src="<?= esc(base_url('assets/images/brand/eo-mark-dark.png'), 'attr') ?>" alt="" width="32" height="32" class="public-brand-logo public-brand-logo-light-mode">
                        <img src="<?= esc(base_url('assets/images/brand/eo-mark-light.png'), 'attr') ?>" alt="" width="32" height="32" class="public-brand-logo public-brand-logo-dark-mode">
                    </span>
                    <span class="fs-5 tracking-tight">ekklesiaONLINE</span>
                </a>

                <div class="d-flex align-items-center gap-2">
                    <!-- Language Switcher -->
                    <div class="dropdown">
                        <button class="btn btn-outline-secondary btn-sm dropdown-toggle d-inline-flex align-items-center gap-1" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= esc(lang('Auth.interfaceLanguage'), 'attr') ?>">
                            <i class="bi bi-globe2" aria-hidden="true"></i>
                            <span><?= esc((string) $localeMap[$activeLocale]['label']) ?></span>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                            <?php foreach ($localeMap as $localeCode => $localeMeta): ?>
                                <li>
                                    <a class="dropdown-item <?= $activeLocale === $localeCode ? 'active' : '' ?>" href="<?= esc(base_url('locale/set/' . $localeCode . '?return=' . rawurlencode($returnUrl)), 'attr') ?>">
                                        <?= esc((string) $localeMeta['label']) ?> &middot; <?= esc((string) $localeMeta['name']) ?>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>

                    <!-- Theme Toggle -->
                    <button type="button" class="btn btn-outline-secondary btn-sm public-icon-btn" id="themeToggleBtn" aria-label="<?= esc(lang('App.themeDark'), 'attr') ?>" aria-pressed="false">
                        <i class="bi bi-moon-stars" id="themeToggleIcon" aria-hidden="true"></i>
                        <span class="visually-hidden" id="themeToggleLabel"><?= esc(lang('App.themeDark')) ?></span>
                    </button>

                    <!-- Auth / Registration Actions -->
                    <?php if (setting('Auth.allowRegistration')): ?>
                        <a href="<?= esc(site_url('register'), 'attr') ?>" class="btn btn-outline-secondary btn-sm d-none d-sm-inline-flex align-items-center">
                            <?= esc(lang('Home.connectParish')) ?>
                        </a>
                    <?php endif; ?>
                    <a href="<?= esc(base_url('login'), 'attr') ?>" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center">
                        <?= esc(lang('Home.signIn')) ?>
                    </a>
                </div>
            </div>
        </div>
    </header>

    <main role="main" class="flex-grow-1 d-flex flex-column">
        <div class="container flex-grow-1 d-flex flex-column">
            <?= $this->renderSection('main') ?>
        </div>
    </main>

    <footer class="public-footer flex-shrink-0 border-top py-3 mt-auto">
        <div class="container">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 small text-body-secondary">
                <span>&copy; <?= date('Y') ?> ekklesiaONLINE. <?= esc(lang('Home.footerRights')) ?></span>
                <?php
                ob_start();
                $hideLegalSection = $this->renderSection('hideLegalLinks');
                $hideLegalLinks   = trim(ob_get_clean() . (string) $hideLegalSection) !== '';
                ?>
                <?php if (! $hideLegalLinks): ?>
                <div class="d-flex flex-wrap align-items-center gap-3">
                    <a href="<?= esc(base_url('privacy-policy'), 'attr') ?>" class="public-footer-link text-body-secondary text-decoration-none"><?= esc(lang('Legal.privacyTitle')) ?></a>
                    <a href="<?= esc(base_url('terms-of-service'), 'attr') ?>" class="public-footer-link text-body-secondary text-decoration-none"><?= esc(lang('Legal.termsTitle')) ?></a>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </footer>

    <?= $this->renderSection('pageScripts') ?>

    <script {csp-script-nonce}>
        (function () {
            var refreshUrl = <?= json_encode(base_url('auth/csrf-token'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?>;
            var defaultTokenName = <?= json_encode(csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

            function tokenInputSelector(tokenName) {
                return 'input[type="hidden"][name="' + tokenName + '"]';
            }

            function updatePageTokens(tokenName, token) {
                document.querySelectorAll(tokenInputSelector(tokenName)).forEach(function (input) {
                    input.value = token;
                });

                var csrfMeta = document.querySelector('meta[name="csrf-token"]');
                if (csrfMeta) {
                    csrfMeta.content = token;
                }
            }

            function resubmit(form) {
                form.setAttribute('data-csrf-refresh-state', 'ready');

                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit();
                    return;
                }

                form.submit();
            }

            document.addEventListener('submit', function (event) {
                var form = event.target;
                if (!(form instanceof HTMLFormElement) || form.hasAttribute('data-csrf-refresh-skip')) {
                    return;
                }

                if ((form.getAttribute('method') || 'get').toLowerCase() !== 'post') {
                    return;
                }

                var state = form.getAttribute('data-csrf-refresh-state') || '';
                if (state === 'ready') {
                    form.removeAttribute('data-csrf-refresh-state');
                    return;
                }
                if (event.defaultPrevented) {
                    return;
                }
                if (state === 'pending') {
                    event.preventDefault();
                    return;
                }

                var tokenInput = form.querySelector(tokenInputSelector(defaultTokenName));
                if (!tokenInput || typeof window.fetch !== 'function') {
                    return;
                }

                event.preventDefault();
                form.setAttribute('data-csrf-refresh-state', 'pending');

                var controller = typeof window.AbortController === 'function' ? new window.AbortController() : null;
                var timeoutId = controller ? window.setTimeout(function () {
                    controller.abort();
                }, 5000) : null;
                var url = refreshUrl + (refreshUrl.indexOf('?') === -1 ? '?' : '&') + '_ts=' + Date.now();

                window.fetch(url, {
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    signal: controller ? controller.signal : undefined
                })
                    .then(function (response) {
                        if (!response.ok) {
                            throw new Error('csrf_refresh_http_' + response.status);
                        }
                        return response.json();
                    })
                    .then(function (payload) {
                        var tokenName = payload && typeof payload.token_name === 'string' && payload.token_name !== ''
                            ? payload.token_name
                            : defaultTokenName;
                        var token = payload && typeof payload.token === 'string' ? payload.token : '';

                        if (!payload || payload.success !== true || token === '') {
                            throw new Error('csrf_refresh_payload_invalid');
                        }

                        updatePageTokens(tokenName, token);
                    })
                    .catch(function () {
                        return null;
                    })
                    .then(function () {
                        if (timeoutId) {
                            window.clearTimeout(timeoutId);
                        }
                        form.removeAttribute('data-csrf-refresh-state');
                        resubmit(form);
                    });
            });
        }());
    </script>

    <script {csp-script-nonce}>
        (function () {
            var storageKey = 'ekklesiaONLINE-theme';
            var root = document.documentElement;
            var colorSchemeMeta = document.querySelector('meta[name="color-scheme"]');
            var mediaQuery = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
            var toggleBtn = document.getElementById('themeToggleBtn');
            var toggleIcon = document.getElementById('themeToggleIcon');
            var toggleLabel = document.getElementById('themeToggleLabel');
            var lightLabel = <?= json_encode((string) lang('App.themeLight'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            var darkLabel = <?= json_encode((string) lang('App.themeDark'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

            function systemTheme() {
                return mediaQuery && mediaQuery.matches ? 'dark' : 'light';
            }

            function readStoredTheme() {
                try {
                    var value = localStorage.getItem(storageKey);
                    return value === 'dark' || value === 'light' ? value : null;
                } catch (error) {
                    return null;
                }
            }

            function renderTheme(theme, storedValue) {
                root.setAttribute('data-bs-theme', theme);
                if (colorSchemeMeta) {
                    colorSchemeMeta.content = storedValue === 'dark' || storedValue === 'light' ? storedValue : 'light dark';
                }
                if (toggleIcon) {
                    toggleIcon.className = theme === 'dark' ? 'bi bi-sun' : 'bi bi-moon-stars';
                }
                var label = theme === 'dark' ? lightLabel : darkLabel;
                if (toggleLabel) {
                    toggleLabel.textContent = label;
                }
                if (toggleBtn) {
                    toggleBtn.setAttribute('aria-label', label);
                    toggleBtn.setAttribute('aria-pressed', theme === 'dark' ? 'true' : 'false');
                }
            }

            function syncFromState() {
                var stored = readStoredTheme();
                renderTheme(stored || systemTheme(), stored);
            }

            syncFromState();

            if (toggleBtn) {
                toggleBtn.addEventListener('click', function () {
                    var current = root.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'light';
                    var target = current === 'dark' ? 'light' : 'dark';
                    var nextStored = null;

                    if (target === systemTheme()) {
                        try {
                            localStorage.removeItem(storageKey);
                        } catch (error) {
                        }
                    } else {
                        nextStored = target;
                        try {
                            localStorage.setItem(storageKey, target);
                        } catch (error) {
                        }
                    }

                    renderTheme(target, nextStored);
                });
            }

            if (mediaQuery && typeof mediaQuery.addEventListener === 'function') {
                mediaQuery.addEventListener('change', function () {
                    if (readStoredTheme() === null) {
                        renderTheme(systemTheme(), null);
                    }
                });
            }

            window.addEventListener('storage', function (event) {
                if (event.key === storageKey || event.key === null) {
                    syncFromState();
                }
            });
        }());
    </script>

    <!-- Bootstrap core JS -->
    <script {csp-script-nonce} src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
</body>

</html>
