<!doctype html>
<html lang="<?= service('request')->getLocale() ?>" data-bs-theme="light">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <meta name="csrf-token" content="<?= csrf_hash() ?>">
    <meta name="csrf-header" content="X-CSRF-TOKEN">
    <script {csp-script-nonce}>
        (function () {
            var storageKey = 'ekklesiaONLINE-theme';
            var savedTheme = null;

            try {
                savedTheme = localStorage.getItem(storageKey);
            } catch (error) {
                savedTheme = null;
            }

            var theme = savedTheme;
            if (theme !== 'dark' && theme !== 'light') {
                theme = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ?
                    'dark' :
                    'light';
            }

            document.documentElement.setAttribute('data-bs-theme', theme);
        }());
    </script>

    <title><?= $this->renderSection('title') ?></title>

    <!-- Bootstrap core CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <!-- SweetAlert2 -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <script {csp-script-nonce} src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.js"></script>

    <?= $this->renderSection('pageStyles') ?>
</head>

<body class="bg-body-secondary">

<?php
$activeLocale = strtolower((string) service('request')->getLocale());
if (!in_array($activeLocale, ['en', 'es', 'fr'], true)) {
    $activeLocale = 'en';
}
$localeMap = [
    'en' => ['label' => 'EN', 'name' => 'English', 'flag' => '🇺🇸'],
    'es' => ['label' => 'ES', 'name' => 'Español', 'flag' => '🇩🇴'],
    'fr' => ['label' => 'FR', 'name' => 'Français', 'flag' => '🇫🇷'],
];
$returnUrl = current_url() . ((string) service('request')->getServer('QUERY_STRING') !== '' ? ('?' . (string) service('request')->getServer('QUERY_STRING')) : '');
?>
    <header class="container py-3 d-flex justify-content-end gap-2">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="themeToggleBtn" aria-label="<?= esc(lang('App.themeDark'), 'attr') ?>" aria-pressed="false">
            <i class="bi bi-moon-stars" id="themeToggleIcon" aria-hidden="true"></i>
            <span class="visually-hidden" id="themeToggleLabel"><?= lang('App.themeDark') ?></span>
        </button>
        <div class="dropdown">
            <button class="btn btn-outline-secondary btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= esc(lang('Auth.interfaceLanguage'), 'attr') ?>">
                <i class="bi bi-translate" aria-hidden="true"></i>
                <span><?= esc((string) $localeMap[$activeLocale]['label']) ?></span>
            </button>
            <ul class="dropdown-menu dropdown-menu-end">
                <?php foreach ($localeMap as $localeCode => $localeMeta): ?>
                    <li>
                        <a class="dropdown-item <?= $activeLocale === $localeCode ? 'active' : '' ?>" href="<?= base_url('locale/set/' . $localeCode . '?return=' . rawurlencode($returnUrl)) ?>">
                            <span class="me-2"><?= esc((string) $localeMeta['flag']) ?></span><?= esc((string) $localeMeta['name']) ?>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </header>
    <main role="main" class="container">
        <?= $this->renderSection('main') ?>
    </main>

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
            var toggleBtn = document.getElementById('themeToggleBtn');
            var toggleIcon = document.getElementById('themeToggleIcon');
            var toggleLabel = document.getElementById('themeToggleLabel');

            function currentTheme() {
                return root.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'light';
            }

            function applyTheme(theme) {
                root.setAttribute('data-bs-theme', theme);
                toggleIcon.className = theme === 'dark' ? 'bi bi-sun' : 'bi bi-moon-stars';
                toggleLabel.textContent = theme === 'dark' ? '<?= esc(lang('App.themeLight'), 'js') ?>' : '<?= esc(lang('App.themeDark'), 'js') ?>';
                toggleBtn.setAttribute('aria-label', toggleLabel.textContent);
                toggleBtn.setAttribute('aria-pressed', theme === 'dark' ? 'true' : 'false');

                try {
                    localStorage.setItem(storageKey, theme);
                } catch (error) {
                }
            }

            applyTheme(currentTheme());
            toggleBtn.addEventListener('click', function () {
                applyTheme(currentTheme() === 'dark' ? 'light' : 'dark');
            });
        }());
    </script>

    <!-- Bootstrap core JS -->
    <script {csp-script-nonce} src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
</body>

</html>