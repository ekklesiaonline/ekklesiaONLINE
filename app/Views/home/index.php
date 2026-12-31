<?php
$request = service('request');
$activeLocale = strtolower((string) ($request->getLocale() ?: config('App')->defaultLocale));
if (! in_array($activeLocale, ['en', 'es', 'fr'], true)) {
    $activeLocale = 'en';
}
$localeMap = [
    'en' => ['label' => 'EN', 'name' => 'English'],
    'es' => ['label' => 'ES', 'name' => 'Español'],
    'fr' => ['label' => 'FR', 'name' => 'Français'],
];
$queryString = (string) $request->getServer('QUERY_STRING');
$returnUrl   = current_url() . ($queryString !== '' ? ('?' . $queryString) : '');

$pillars = [
    [
        'accent' => 'primary',
        'icon'   => 'bi-people',
        'badge'  => 'border-primary text-primary',
        'iconTx' => 'border-primary text-primary',
        'label'  => lang('Home.pillarDirectoryBadge'),
        'title'  => lang('Home.pillarDirectoryTitle'),
        'body'   => lang('Home.pillarDirectoryBody'),
    ],
    [
        'accent' => 'success',
        'icon'   => 'bi-book',
        'badge'  => 'border-success text-success',
        'iconTx' => 'border-success text-success',
        'label'  => lang('Home.pillarWorshipBadge'),
        'title'  => lang('Home.pillarWorshipTitle'),
        'body'   => lang('Home.pillarWorshipBody'),
    ],
    [
        'accent' => 'warning',
        'icon'   => 'bi-telephone-outbound',
        'badge'  => 'border-warning text-warning-emphasis',
        'iconTx' => 'border-warning text-warning-emphasis',
        'label'  => lang('Home.pillarPastoralBadge'),
        'title'  => lang('Home.pillarPastoralTitle'),
        'body'   => lang('Home.pillarPastoralBody'),
    ],
    [
        'accent' => 'info',
        'icon'   => 'bi-bank2',
        'badge'  => 'border-info text-info-emphasis',
        'iconTx' => 'border-info text-info-emphasis',
        'label'  => lang('Home.pillarStewardshipBadge'),
        'title'  => lang('Home.pillarStewardshipTitle'),
        'body'   => lang('Home.pillarStewardshipBody'),
    ],
];
?>
<!DOCTYPE html>
<html lang="<?= esc($activeLocale, 'attr') ?>" data-bs-theme="light">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light dark">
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
    <title><?= esc(lang('Home.title')) ?></title>
    <link rel="icon" type="image/png" href="<?= esc(base_url('assets/images/brand/eo-mark-dark.png'), 'attr') ?>">

    <!-- Bootstrap 5.3 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= base_url('assets/css/ui-utilities.css') ?>">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">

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

        .public-viewport-shell {
            min-height: 100vh;
            min-height: 100dvh;
        }

        .public-main-shell {
            min-height: 0;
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

        .public-hero-title {
            font-size: clamp(1.65rem, 2.35vw, 2.25rem);
            line-height: 1.18;
            text-wrap: balance;
        }

        .public-hero-lead {
            max-width: 60ch;
            text-wrap: pretty;
        }

        .card {
            background-color: var(--app-surface);
            border-color: var(--app-border);
            box-shadow: var(--app-shadow);
        }

        .card-public {
            border-radius: 1rem;
        }

        .brand-bar {
            background: var(--app-sidebar-bg);
            color: #ffffff;
        }

        .brand-bar-subtitle {
            color: rgba(255, 255, 255, 0.8);
        }

        .public-surface-muted {
            background-color: var(--app-surface-muted);
        }

        .stat-card {
            border-left: 4px solid;
        }

        .stat-card.primary {
            border-left-color: #0d6efd;
        }

        .stat-card.success {
            border-left-color: #198754;
        }

        .stat-card.warning {
            border-left-color: #ffc107;
        }

        .stat-card.info {
            border-left-color: #0dcaf0;
        }

        .public-pillar-icon {
            width: 2rem;
            height: 2rem;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }

        .public-tabular-nums {
            font-variant-numeric: tabular-nums;
        }

        .public-footer-link:hover {
            color: var(--bs-body-color) !important;
        }
    </style>
</head>

<body>
    <div class="public-viewport-shell d-flex flex-column">
        <!-- Compact Frosted Public Header -->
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
                        <a href="<?= esc(base_url('register'), 'attr') ?>" class="btn btn-outline-secondary btn-sm d-none d-sm-inline-flex align-items-center">
                            <?= esc(lang('Home.connectParish')) ?>
                        </a>
                        <a href="<?= esc(base_url('login'), 'attr') ?>" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center">
                            <?= esc(lang('Home.signIn')) ?>
                        </a>
                    </div>
                </div>
            </div>
        </header>

        <!-- Main Single-Viewport Workspace -->
        <main id="top" class="public-main-shell flex-grow-1 d-flex align-items-center py-4">
            <div class="container">
                <!-- Editorial Intro & Sample Parish Card -->
                <div class="row g-4 align-items-center mb-4">
                    <!-- Left: Editorial Hero Copy -->
                    <div class="col-lg-7">
                        <div class="mb-3">
                            <span class="badge rounded-pill border border-primary text-primary fw-normal px-3 py-2 d-inline-flex align-items-center gap-2">
                                <i class="bi bi-shield-check" aria-hidden="true"></i>
                                <span><?= esc(lang('Home.heroBadge')) ?></span>
                            </span>
                        </div>

                        <h1 class="fw-semibold mb-3 public-hero-title">
                            <?= esc(lang('Home.heroHeading')) ?>
                        </h1>

                        <p class="text-body-secondary mb-0 public-hero-lead">
                            <?= esc(lang('Home.heroSubheading')) ?>
                        </p>
                    </div>

                    <!-- Right: Compact Sample Parish Preview Card -->
                    <div class="col-lg-5">
                        <article class="card card-public shadow-sm overflow-hidden mb-0" aria-label="<?= esc(lang('Home.previewCardAria'), 'attr') ?>">
                            <div class="brand-bar px-3 py-2 d-flex align-items-center justify-content-between gap-2">
                                <div>
                                    <div class="fw-semibold"><?= esc(lang('Home.previewParishName')) ?></div>
                                    <div class="small brand-bar-subtitle"><?= esc(lang('Home.previewParishSubtitle')) ?></div>
                                </div>
                                <span class="badge rounded-pill border border-light text-white fw-normal">
                                    <?= esc(lang('Home.previewStatusActive')) ?>
                                </span>
                            </div>

                            <div class="card-body p-3 d-flex flex-column gap-2">
                                <!-- Left-Accented Mini KPIs -->
                                <div class="row g-2">
                                    <div class="col-4">
                                        <div class="card stat-card primary public-surface-muted h-100 shadow-none mb-0">
                                            <div class="card-body p-2">
                                                <div class="small text-body-secondary"><?= esc(lang('Home.previewMembersLabel')) ?></div>
                                                <div class="h4 fw-semibold mb-0 public-tabular-nums">286</div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-4">
                                        <div class="card stat-card success public-surface-muted h-100 shadow-none mb-0">
                                            <div class="card-body p-2">
                                                <div class="small text-body-secondary"><?= esc(lang('Home.previewGoodStandingLabel')) ?></div>
                                                <div class="h4 fw-semibold mb-0 public-tabular-nums">214</div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-4">
                                        <div class="card stat-card warning public-surface-muted h-100 shadow-none mb-0">
                                            <div class="card-body p-2">
                                                <div class="small text-body-secondary"><?= esc(lang('Home.previewFollowUpsLabel')) ?></div>
                                                <div class="h4 fw-semibold mb-0 public-tabular-nums">11</div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Sample Recent Worship Service -->
                                <div class="border rounded overflow-hidden">
                                    <div class="public-surface-muted border-bottom px-3 py-1 d-flex align-items-center justify-content-between gap-2 small text-body-secondary">
                                        <span><?= esc(lang('Home.previewRecentServiceHeading')) ?></span>
                                        <span><?= esc(lang('Home.previewAttendedCommLabel')) ?></span>
                                    </div>
                                    <div class="px-3 py-2 d-flex align-items-center justify-content-between gap-2">
                                        <div>
                                            <div class="fw-medium small"><?= esc(lang('Home.previewSampleServiceName')) ?></div>
                                            <div class="small text-body-secondary public-tabular-nums"><?= esc(lang('Home.previewSampleServiceDate')) ?></div>
                                        </div>
                                        <span class="fw-semibold small public-tabular-nums">198 / 176</span>
                                    </div>
                                </div>

                                <!-- Preview Card Footer -->
                                <div class="pt-2 border-top d-flex flex-wrap align-items-center justify-content-between gap-2">
                                    <span class="small text-body-secondary"><?= esc(lang('Home.previewFooterPrompt')) ?></span>
                                    <a href="<?= esc(base_url('register'), 'attr') ?>" class="btn btn-outline-primary btn-sm">
                                        <?= esc(lang('Home.previewRequestRegistration')) ?>
                                    </a>
                                </div>
                            </div>
                        </article>
                    </div>
                </div>

                <!-- 4 Fixed Capability Tiles (2x2 Grid) -->
                <section id="capabilities" aria-label="<?= esc(lang('Home.capabilitiesAriaLabel'), 'attr') ?>">
                    <div class="row g-3">
                        <?php foreach ($pillars as $pillar): ?>
                            <div class="col-12 col-md-6">
                                <article class="card stat-card <?= esc($pillar['accent'], 'attr') ?> h-100 shadow-sm mb-0">
                                    <div class="card-body p-3 d-flex flex-column gap-2">
                                        <div class="d-flex align-items-center justify-content-between gap-2">
                                            <span class="public-pillar-icon rounded-circle border <?= esc($pillar['iconTx'], 'attr') ?>">
                                                <i class="bi <?= esc($pillar['icon'], 'attr') ?>" aria-hidden="true"></i>
                                            </span>
                                            <span class="badge rounded-pill border <?= esc($pillar['badge'], 'attr') ?> fw-normal">
                                                <?= esc($pillar['label']) ?>
                                            </span>
                                        </div>
                                        <h2 class="h6 fw-semibold mb-0"><?= esc($pillar['title']) ?></h2>
                                        <p class="small text-body-secondary mb-0"><?= esc($pillar['body']) ?></p>
                                    </div>
                                </article>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
            </div>
        </main>

        <!-- Single-Line Institutional Footer -->
        <footer class="public-footer flex-shrink-0 border-top py-3 mt-auto">
            <div class="container">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 small text-body-secondary">
                    <span>&copy; <?= date('Y') ?> ekklesiaONLINE. <?= esc(lang('Home.footerRights')) ?></span>
                    <div class="d-flex flex-wrap align-items-center gap-3">
                        <a href="<?= esc(base_url('privacy-policy'), 'attr') ?>" class="public-footer-link text-body-secondary text-decoration-none"><?= esc(lang('Legal.privacyTitle')) ?></a>
                        <a href="<?= esc(base_url('terms-of-service'), 'attr') ?>" class="public-footer-link text-body-secondary text-decoration-none"><?= esc(lang('Legal.termsTitle')) ?></a>
                    </div>
                </div>
            </div>
        </footer>
    </div>

    <!-- Bootstrap 5.3 JS -->
    <script {csp-script-nonce} src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>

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
</body>

</html>
