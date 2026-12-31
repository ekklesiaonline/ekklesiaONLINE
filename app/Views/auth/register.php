<?= $this->extend(config('Auth')->views['layout']) ?>

<?= $this->section('title') ?><?= esc(lang('Auth.register')) ?><?= $this->endSection() ?>

<?= $this->section('pageStyles') ?>
<style {csp-style-nonce}>
    .register-parish-dropdown {
        z-index: 1050;
    }

    .register-parish-listbox {
        max-height: 20rem;
        overflow-y: auto;
    }

    .register-parish-listbox .list-group-item.active {
        z-index: 2;
    }

    .register-parish-listbox .list-group-item.active .text-body-secondary {
        color: rgba(var(--bs-white-rgb), 0.85) !important;
    }

    .register-parish-listbox .list-group-item.active .badge {
        color: var(--bs-white) !important;
        border-color: rgba(var(--bs-white-rgb), 0.65) !important;
    }

    .register-parish-mark {
        padding: 0 0.1em;
        border-radius: 0.15rem;
        background-color: rgba(var(--bs-warning-rgb), 0.3);
        color: inherit;
    }

    .register-parish-listbox .list-group-item.active .register-parish-mark {
        background-color: rgba(var(--bs-white-rgb), 0.25);
        color: var(--bs-white);
    }
</style>
<?= $this->endSection() ?>

<?= $this->section('main') ?>
<?php
$selectedParish = $selectedParish ?? null;
$initialParishes = $initialParishes ?? [];
$dioceses = $dioceses ?? [];
$parishSearchUrl = (string) ($parishSearchUrl ?? site_url('register/parishes'));
$minQueryChars = (int) ($minQueryChars ?? 2);
$minNumericDigits = (int) ($minNumericDigits ?? \App\Services\RegistrationParishLookupService::MIN_NUMERIC_DIGITS);

$formatDioceseLabel = static function (string $dioceseName, string $prefix): string {
    $trimmed = trim($dioceseName);
    if ($trimmed === '') {
        return '';
    }

    if (preg_match('/^(diocese|di[oó]cesis|dioc[eè]se|convocation|episcopal diocese)\b/i', $trimmed) === 1) {
        return $trimmed;
    }

    return $prefix . ': ' . $trimmed;
};

$formatProvinceLabel = static function (string $provinceName, string $prefix): string {
    $trimmed = trim($provinceName);
    if ($trimmed === '') {
        return '';
    }

    if (preg_match('/^(province|provincia)\b/i', $trimmed) === 1) {
        return $trimmed;
    }

    return $prefix . ': ' . $trimmed;
};

$sessionErrors = session('errors');
$parishErrorText = is_array($sessionErrors) && isset($sessionErrors['parish_id'])
    ? trim((string) $sessionErrors['parish_id'])
    : '';
$hasParishError = $parishErrorText !== '';

$selectedId = is_array($selectedParish) ? (string) ($selectedParish['id'] ?? '') : '';
$selectedName = is_array($selectedParish) ? (string) ($selectedParish['name'] ?? '') : '';
$selectedAddress = is_array($selectedParish) ? (string) ($selectedParish['address_line'] ?? '') : '';
$selectedDiocese = is_array($selectedParish) ? $formatDioceseLabel((string) ($selectedParish['diocese_name'] ?? ''), (string) lang('Auth.parishDiocesePrefix')) : '';
$selectedProvince = is_array($selectedParish) ? $formatProvinceLabel((string) ($selectedParish['province_name'] ?? ''), (string) lang('Auth.parishProvincePrefix')) : '';
$selectedUeid = is_array($selectedParish) ? (string) ($selectedParish['parish_ueid'] ?? '') : '';
?>
<div class="py-4 my-auto w-100 d-flex justify-content-center">
    <article class="card auth-card-public auth-register-card w-100 mb-0">
        <!-- Signature Slate Brand Bar -->
        <div class="auth-brand-bar px-4 py-3 d-flex align-items-start justify-content-between gap-2">
            <div>
                <h1 class="h5 fw-semibold mb-1 text-white"><?= esc(lang('Auth.registerHeading')) ?></h1>
                <p class="small auth-brand-bar-subtitle mb-0"><?= esc(lang('Auth.registerSubheading')) ?></p>
            </div>
            <span class="badge rounded-pill border border-light text-white fw-normal flex-shrink-0"><?= esc(lang('Auth.registerBadge')) ?></span>
        </div>

        <!-- Compact Inline 3-Step Onboarding Strip -->
        <div class="auth-step-strip px-4 py-2 border-bottom d-flex flex-wrap align-items-center justify-content-center gap-2 small">
            <span class="badge border border-primary text-primary fw-normal"><?= esc(lang('Auth.registerStep1')) ?></span>
            <i class="bi bi-arrow-right text-body-secondary" aria-hidden="true"></i>
            <span class="text-body-secondary"><?= esc(lang('Auth.registerStep2')) ?></span>
            <i class="bi bi-arrow-right text-body-secondary" aria-hidden="true"></i>
            <span class="text-body-secondary"><?= esc(lang('Auth.registerStep3')) ?></span>
        </div>

        <div class="card-body p-4">
            <?php if (session('error') !== null): ?>
                <div class="alert alert-danger" role="alert"><?= esc((string) session('error')) ?></div>
            <?php elseif ($sessionErrors !== null): ?>
                <div class="alert alert-danger" role="alert">
                    <?php if (is_array($sessionErrors)): ?>
                        <?php foreach ($sessionErrors as $error): ?>
                            <?= esc((string) $error) ?><br>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <?= esc((string) $sessionErrors) ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="auth-info-callout rounded px-3 py-2 small mb-3 d-flex align-items-start gap-2" role="note">
                <i class="bi bi-info-circle text-info-emphasis mt-1 flex-shrink-0" aria-hidden="true"></i>
                <span><?= esc(lang('Auth.registerClergyNotice')) ?></span>
            </div>

            <form action="<?= esc(url_to('register'), 'attr') ?>" method="post" id="selfRegisterForm">
                <?= csrf_field() ?>

                <input type="hidden" name="username" id="registerUsername" value="<?= esc((string) old('username'), 'attr') ?>">
                <input type="hidden" id="registerParish" name="parish_id" value="<?= esc($selectedId, 'attr') ?>">

                <div class="mb-3">
                    <div id="selectedParishCard" class="card border-primary-subtle bg-body-tertiary shadow-none<?= $selectedId !== '' ? '' : ' d-none' ?>">
                        <div class="card-body p-3">
                            <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                                <span class="small text-body-secondary"><?= esc(lang('Auth.parishSelectedLabel')) ?></span>
                                <button type="button" class="btn btn-outline-secondary btn-sm" id="changeParishBtn">
                                    <?= esc(lang('Auth.parishChange')) ?>
                                </button>
                            </div>
                            <div class="d-flex align-items-start gap-2">
                                <i class="bi bi-check-circle-fill text-success mt-1" aria-hidden="true"></i>
                                <div class="flex-grow-1 min-w-0">
                                    <div class="fw-semibold" id="selectedParishName"><?= esc($selectedName) ?></div>
                                    <div class="small text-body-secondary mt-1<?= $selectedAddress !== '' ? '' : ' d-none' ?>" id="selectedParishAddressRow">
                                        <i class="bi bi-geo-alt me-1" aria-hidden="true"></i><span id="selectedParishAddress"><?= esc($selectedAddress) ?></span>
                                    </div>
                                    <div class="d-flex flex-wrap gap-1 mt-2" id="selectedParishMeta">
                                        <?php if ($selectedDiocese !== ''): ?>
                                            <span class="badge border border-secondary text-body-secondary fw-normal"><?= esc($selectedDiocese) ?></span>
                                        <?php endif; ?>
                                        <?php if ($selectedProvince !== ''): ?>
                                            <span class="badge border border-secondary text-body-secondary fw-normal"><?= esc($selectedProvince) ?></span>
                                        <?php endif; ?>
                                        <?php if ($selectedUeid !== ''): ?>
                                            <span class="badge border border-secondary text-body-secondary fw-normal font-monospace"><?= esc($selectedUeid) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div id="parishSearchArea" class="<?= $selectedId !== '' ? 'd-none' : '' ?>">
                        <?php if (count($dioceses) > 1): ?>
                            <div class="mb-2" id="diocesePicker">
                                <div id="selectedDioceseCard" class="card border-primary-subtle bg-body-tertiary shadow-none mb-2 d-none">
                                    <div class="card-body p-3">
                                        <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                                            <span class="small text-body-secondary"><?= esc(lang('Auth.dioceseSelectedLabel')) ?></span>
                                            <button type="button" class="btn btn-outline-secondary btn-sm" id="changeDioceseBtn">
                                                <?= esc(lang('Auth.parishChange')) ?>
                                            </button>
                                        </div>
                                        <div class="d-flex align-items-start gap-2">
                                            <i class="bi bi-check-circle-fill text-success mt-1" aria-hidden="true"></i>
                                            <div class="flex-grow-1 min-w-0">
                                                <div class="fw-semibold" id="selectedDioceseName"></div>
                                                <div class="d-flex flex-wrap gap-1 mt-2" id="selectedDioceseMeta"></div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div id="dioceseSearchArea">
                                    <label for="registerDioceseLookup" class="form-label small text-body-secondary mb-1"><?= esc(lang('Auth.parishFilterDiocese')) ?></label>
                                    <div class="position-relative">
                                        <input
                                            type="text"
                                            class="form-control"
                                            id="registerDioceseLookup"
                                            role="combobox"
                                            aria-autocomplete="list"
                                            aria-expanded="false"
                                            aria-controls="registerDioceseListbox"
                                            autocomplete="off"
                                            placeholder="<?= esc(lang('Auth.dioceseSearchPlaceholder'), 'attr') ?>"
                                        >
                                        <div id="registerDioceseDropdown" class="position-absolute w-100 mt-1 d-none shadow-sm border rounded bg-body register-parish-dropdown">
                                            <div id="registerDioceseListbox" role="listbox" class="list-group list-group-flush register-parish-listbox"></div>
                                            <div id="registerDioceseStatus" role="status" aria-live="polite" class="px-3 py-2 small text-body-secondary bg-body-tertiary border-top d-none"></div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>

                        <label for="registerParishLookup" class="form-label mb-1"><?= esc(lang('Auth.parish')) ?></label>

                        <div class="position-relative">
                            <input
                                type="text"
                                class="form-control<?= $hasParishError ? ' is-invalid' : '' ?>"
                                id="registerParishLookup"
                                role="combobox"
                                aria-autocomplete="list"
                                aria-expanded="false"
                                aria-controls="registerParishListbox"
                                aria-describedby="registerParishHelp"
                                autocomplete="off"
                                placeholder="<?= esc(lang('Auth.parishSearchPlaceholder'), 'attr') ?>"
                                value="<?= esc(is_array($selectedParish) ? (string) ($selectedParish['label'] ?? '') : '', 'attr') ?>"
                                <?= $selectedId === '' ? 'required' : '' ?>
                            >
                            <div class="invalid-feedback" id="registerParishError"><?= esc($parishErrorText) ?></div>
                            <div id="registerParishDropdown" class="position-absolute w-100 mt-1 d-none shadow-sm border rounded bg-body register-parish-dropdown">
                                <div id="registerParishListbox" role="listbox" class="list-group list-group-flush register-parish-listbox"></div>
                                <div id="registerParishStatus" role="status" aria-live="polite" class="px-3 py-2 small text-body-secondary bg-body-tertiary border-top d-none"></div>
                            </div>
                        </div>
                        <div id="registerParishHelp" class="form-text"><?= esc(lang('Auth.parishSearchHelp')) ?></div>
                    </div>
                </div>

                <div class="form-floating mb-3">
                    <input type="email" class="form-control" id="registerEmail" name="email" inputmode="email" autocomplete="email" placeholder="<?= esc(lang('Auth.email'), 'attr') ?>" value="<?= esc((string) old('email'), 'attr') ?>" required>
                    <label for="registerEmail"><?= esc(lang('Auth.email')) ?></label>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-12 col-sm-6">
                        <div class="input-group">
                            <div class="form-floating">
                                <input type="password" class="form-control" id="registerPassword" name="password" autocomplete="new-password" placeholder="<?= esc(lang('Auth.password'), 'attr') ?>" required>
                                <label for="registerPassword"><?= esc(lang('Auth.password')) ?></label>
                            </div>
                            <button type="button" class="btn btn-outline-secondary password-toggle-btn" data-target="registerPassword" aria-label="<?= esc(lang('Auth.showPassword'), 'attr') ?>" aria-pressed="false">
                                <i class="bi bi-eye" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>

                    <div class="col-12 col-sm-6">
                        <div class="input-group">
                            <div class="form-floating">
                                <input type="password" class="form-control" id="registerPasswordConfirm" name="password_confirm" autocomplete="new-password" placeholder="<?= esc(lang('Auth.passwordConfirm'), 'attr') ?>" required>
                                <label for="registerPasswordConfirm"><?= esc(lang('Auth.passwordConfirm')) ?></label>
                            </div>
                            <button type="button" class="btn btn-outline-secondary password-toggle-btn" data-target="registerPasswordConfirm" aria-label="<?= esc(lang('Auth.showPassword'), 'attr') ?>" aria-pressed="false">
                                <i class="bi bi-eye" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>
                </div>

                <div class="d-grid">
                    <button type="submit" class="btn btn-outline-primary"><?= esc(lang('Auth.registerButton')) ?></button>
                </div>
            </form>
        </div>

        <div class="auth-card-footer px-4 py-3 border-top text-center small text-body-secondary">
            <?= esc(lang('Auth.haveAccount')) ?> <a href="<?= esc(url_to('login'), 'attr') ?>" class="link-primary fw-medium"><?= esc(lang('Auth.login')) ?></a>
        </div>
    </article>
</div>
<?= $this->endSection() ?>

<?= $this->section('pageScripts') ?>
<script {csp-script-nonce}>
    (function () {
        const emailInput = document.getElementById('registerEmail');
        const usernameInput = document.getElementById('registerUsername');
        const parishIdInput = document.getElementById('registerParish');
        const parishLookupInput = document.getElementById('registerParishLookup');
        const parishDropdown = document.getElementById('registerParishDropdown');
        const parishListbox = document.getElementById('registerParishListbox');
        const parishStatus = document.getElementById('registerParishStatus');
        const parishError = document.getElementById('registerParishError');
        const dioceseLookupInput = document.getElementById('registerDioceseLookup');
        const dioceseDropdown = document.getElementById('registerDioceseDropdown');
        const dioceseListbox = document.getElementById('registerDioceseListbox');
        const dioceseStatus = document.getElementById('registerDioceseStatus');
        const dioceseSearchArea = document.getElementById('dioceseSearchArea');
        const selectedDioceseCard = document.getElementById('selectedDioceseCard');
        const selectedDioceseName = document.getElementById('selectedDioceseName');
        const selectedDioceseMeta = document.getElementById('selectedDioceseMeta');
        const changeDioceseBtn = document.getElementById('changeDioceseBtn');
        const parishSearchArea = document.getElementById('parishSearchArea');
        const selectedParishCard = document.getElementById('selectedParishCard');
        const selectedParishName = document.getElementById('selectedParishName');
        const selectedParishAddressRow = document.getElementById('selectedParishAddressRow');
        const selectedParishAddress = document.getElementById('selectedParishAddress');
        const selectedParishMeta = document.getElementById('selectedParishMeta');
        const changeParishBtn = document.getElementById('changeParishBtn');
        const form = document.getElementById('selfRegisterForm');

        const initialParishes = <?= json_encode($initialParishes, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const initialSelectedParish = <?= json_encode($selectedParish, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const dioceseOptions = <?= json_encode(array_values($dioceses), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const parishSearchUrl = <?= json_encode($parishSearchUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const minQueryChars = <?= (int) $minQueryChars ?>;
        const minNumericDigits = <?= (int) $minNumericDigits ?>;
        const usStateCodes = <?= json_encode(\App\Services\RegistrationParishLookupService::stateCodes(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        const i18n = {
            selectionRequired: <?= json_encode((string) lang('Auth.parishSelectionRequired'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            diocesePrefix: <?= json_encode((string) lang('Auth.parishDiocesePrefix'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            provincePrefix: <?= json_encode((string) lang('Auth.parishProvincePrefix'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            searching: <?= json_encode((string) lang('Auth.parishSearching'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            noResults: <?= json_encode((string) lang('Auth.parishNoResults'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            dioceseNoResults: <?= json_encode((string) lang('Auth.dioceseNoResults'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            typeMore: <?= json_encode((string) lang('Auth.parishTypeMore'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            typeMoreDigits: <?= json_encode((string) lang('Auth.parishTypeMoreDigits'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            showingTruncated: <?= json_encode((string) lang('Auth.parishShowingTruncated'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            searchError: <?= json_encode((string) lang('Auth.parishSearchError'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            rateLimited: <?= json_encode((string) lang('Auth.parishRateLimited'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            showPassword: <?= json_encode((string) lang('Auth.showPassword'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            hidePassword: <?= json_encode((string) lang('Auth.hidePassword'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        };

        const hasPreloadedParishes = Array.isArray(initialParishes) && initialParishes.length > 0;
        const hasDiocesePicker = Boolean(
            dioceseLookupInput && dioceseDropdown && dioceseListbox && dioceseStatus &&
            dioceseSearchArea && selectedDioceseCard && selectedDioceseName && selectedDioceseMeta &&
            changeDioceseBtn && Array.isArray(dioceseOptions) && dioceseOptions.length > 0
        );

        let selectedDioceseId = '';
        let currentDioceseItems = [];
        let dioceseActiveIndex = -1;
        let currentItems = [];
        let activeIndex = -1;
        let debounceTimer = null;
        let activeController = null;
        let lastSearchQuery = '';

        function syncUsername() {
            const email = (emailInput.value || '').trim().toLowerCase();
            if (!email) {
                usernameInput.value = '';
                return;
            }
            const localPart = email.split('@')[0] || '';
            usernameInput.value = localPart.replace(/[^a-z0-9.]/g, '.').replace(/\.+/g, '.').replace(/^\.|\.$/g, '') || email;
        }

        function normalizeText(text) {
            let base = String(text || '').toLowerCase();
            if (typeof base.normalize === 'function') {
                base = base.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
            }
            base = base.replace(/['’`.]/g, '');
            try {
                base = base.replace(new RegExp('[^\\p{L}\\p{N}]+', 'gu'), ' ');
            } catch (e) {
                base = base.replace(/[^a-z0-9]+/gi, ' ');
            }
            base = base.replace(/\bsaint\b/g, 'st');
            return base.replace(/\s+/g, ' ').trim();
        }

        const usStateCodeSet = new Set(Object.values(usStateCodes));

        function stateCodeFor(normalizedState) {
            if (Object.prototype.hasOwnProperty.call(usStateCodes, normalizedState)) {
                return usStateCodes[normalizedState];
            }
            return usStateCodeSet.has(normalizedState) ? normalizedState : '';
        }

        function normalizeDigits(text) {
            return String(text || '').replace(/\D+/g, '');
        }

        function formatDiocese(name) {
            const trimmed = String(name || '').trim();
            if (!trimmed) {
                return '';
            }
            if (/^(diocese|di[oó]cesis|dioc[eè]se|convocation|episcopal diocese)\b/i.test(trimmed)) {
                return trimmed;
            }
            return i18n.diocesePrefix + ': ' + trimmed;
        }

        function formatProvince(name) {
            const trimmed = String(name || '').trim();
            if (!trimmed) {
                return '';
            }
            if (/^(province|provincia)\b/i.test(trimmed)) {
                return trimmed;
            }
            return i18n.provincePrefix + ': ' + trimmed;
        }

        function openDioceseDropdown() {
            if (!hasDiocesePicker) {
                return;
            }
            dioceseDropdown.classList.remove('d-none');
            dioceseLookupInput.setAttribute('aria-expanded', currentDioceseItems.length > 0 ? 'true' : 'false');
        }

        function closeDioceseDropdown() {
            if (!hasDiocesePicker) {
                return;
            }
            dioceseDropdown.classList.add('d-none');
            dioceseListbox.classList.add('d-none');
            dioceseStatus.classList.add('d-none');
            dioceseLookupInput.setAttribute('aria-expanded', 'false');
            dioceseLookupInput.removeAttribute('aria-activedescendant');
            dioceseActiveIndex = -1;
        }

        function setDioceseStatus(message, isError, keepListbox) {
            if (!hasDiocesePicker) {
                return;
            }

            if (!keepListbox) {
                currentDioceseItems = [];
                dioceseActiveIndex = -1;
                dioceseListbox.replaceChildren();
                dioceseListbox.classList.add('d-none');
            }

            if (message) {
                dioceseStatus.textContent = message;
                dioceseStatus.className = 'px-3 py-2 small bg-body-tertiary ' +
                    (keepListbox ? 'border-top ' : '') +
                    (isError ? 'text-danger' : 'text-body-secondary');
                dioceseStatus.classList.remove('d-none');
            } else {
                dioceseStatus.textContent = '';
                dioceseStatus.classList.add('d-none');
            }

            openDioceseDropdown();
        }

        function setActiveDioceseOption(index) {
            if (!hasDiocesePicker) {
                return;
            }
            const options = dioceseListbox.querySelectorAll('[role="option"]');
            options.forEach((opt, idx) => {
                if (idx === index) {
                    opt.classList.add('active');
                    opt.setAttribute('aria-selected', 'true');
                    dioceseLookupInput.setAttribute('aria-activedescendant', opt.id);
                    opt.scrollIntoView({ block: 'nearest' });
                } else {
                    opt.classList.remove('active');
                    opt.setAttribute('aria-selected', 'false');
                }
            });
            dioceseActiveIndex = index;
        }

        function renderDioceseResults(items) {
            if (!hasDiocesePicker) {
                return;
            }

            currentDioceseItems = Array.isArray(items) ? items : [];
            dioceseActiveIndex = -1;
            dioceseListbox.replaceChildren();

            if (currentDioceseItems.length === 0) {
                setDioceseStatus(i18n.dioceseNoResults, false, false);
                return;
            }

            const rawTokens = (dioceseLookupInput.value || '').trim().split(/[\s,]+/).filter(Boolean);

            currentDioceseItems.forEach((item, index) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.tabIndex = -1;
                button.id = 'registerDioceseOption-' + index;
                button.setAttribute('role', 'option');
                button.setAttribute('aria-selected', 'false');
                button.className = 'list-group-item list-group-item-action text-start py-2';

                const topRow = document.createElement('div');
                topRow.className = 'd-flex justify-content-between align-items-start gap-2';

                const nameSpan = document.createElement('span');
                nameSpan.className = 'fw-semibold';
                appendHighlightedText(nameSpan, item.name || '', rawTokens);
                topRow.appendChild(nameSpan);

                const provinceText = formatProvince(item.province_name || '');
                if (provinceText !== '') {
                    const provinceBadge = buildMetaBadge(provinceText, 'flex-shrink-0');
                    topRow.appendChild(provinceBadge);
                }

                button.appendChild(topRow);

                button.addEventListener('mousedown', function (event) {
                    event.preventDefault();
                });

                button.addEventListener('click', function () {
                    selectDiocese(item);
                });

                dioceseListbox.appendChild(button);
            });

            dioceseListbox.classList.remove('d-none');
            setDioceseStatus('', false, true);
        }

        function filterDioceseOptions() {
            if (!hasDiocesePicker) {
                return;
            }

            const normalizedQuery = normalizeText(dioceseLookupInput.value || '');
            const tokens = normalizedQuery ? normalizedQuery.split(' ').filter(Boolean) : [];
            const filtered = dioceseOptions.filter((item) => {
                if (tokens.length === 0) {
                    return true;
                }
                const haystack = normalizeText([
                    item.name || '',
                    item.province_name || '',
                ].join(' '));

                return tokens.every((token) => haystack.includes(token));
            });

            renderDioceseResults(filtered);
        }

        function filterDioceseOptionsExclusively() {
            closeDropdown();
            filterDioceseOptions();
        }

        function handleDioceseFilterChange(showParishResults) {
            parishIdInput.value = '';
            parishLookupInput.required = true;
            parishLookupInput.classList.remove('is-invalid');
            parishLookupInput.setCustomValidity('');

            if (showParishResults) {
                triggerSearch(true);
                return;
            }

            cancelPendingSearch();
            closeDropdown();
        }

        function selectDiocese(item) {
            if (!hasDiocesePicker) {
                return;
            }

            selectedDioceseId = String(item.id || '');
            dioceseLookupInput.value = item.name || '';
            selectedDioceseName.textContent = item.name || '';
            selectedDioceseMeta.replaceChildren();

            const provinceText = formatProvince(item.province_name || '');
            if (provinceText !== '') {
                selectedDioceseMeta.appendChild(buildMetaBadge(provinceText, ''));
            }

            closeDioceseDropdown();
            dioceseSearchArea.classList.add('d-none');
            selectedDioceseCard.classList.remove('d-none');
            handleDioceseFilterChange(true);
            parishLookupInput.focus();
        }

        function clearDioceseSelection(focusSearch) {
            if (!hasDiocesePicker) {
                return;
            }

            selectedDioceseId = '';
            dioceseLookupInput.value = '';
            selectedDioceseName.textContent = '';
            selectedDioceseMeta.replaceChildren();
            selectedDioceseCard.classList.add('d-none');
            dioceseSearchArea.classList.remove('d-none');
            handleDioceseFilterChange(false);

            if (focusSearch) {
                dioceseLookupInput.focus();
                filterDioceseOptions();
            }
        }

        function cancelPendingSearch() {
            if (debounceTimer !== null) {
                clearTimeout(debounceTimer);
                debounceTimer = null;
            }
            if (activeController) {
                activeController.abort();
                activeController = null;
            }
        }

        function openDropdown() {
            parishDropdown.classList.remove('d-none');
            parishLookupInput.setAttribute('aria-expanded', currentItems.length > 0 ? 'true' : 'false');
        }

        function closeDropdown() {
            cancelPendingSearch();
            parishDropdown.classList.add('d-none');
            parishListbox.classList.add('d-none');
            parishStatus.classList.add('d-none');
            parishLookupInput.setAttribute('aria-expanded', 'false');
            parishLookupInput.removeAttribute('aria-activedescendant');
            activeIndex = -1;
        }

        function setStatus(message, isError, keepListbox) {
            if (!keepListbox) {
                currentItems = [];
                activeIndex = -1;
                parishListbox.replaceChildren();
                parishListbox.classList.add('d-none');
            }

            if (message) {
                parishStatus.textContent = message;
                parishStatus.className = 'px-3 py-2 small bg-body-tertiary ' +
                    (keepListbox ? 'border-top ' : '') +
                    (isError ? 'text-danger' : 'text-body-secondary');
                parishStatus.classList.remove('d-none');
            } else {
                parishStatus.textContent = '';
                parishStatus.classList.add('d-none');
            }

            openDropdown();
        }

        function setActiveOption(index) {
            const options = parishListbox.querySelectorAll('[role="option"]');
            options.forEach((opt, idx) => {
                if (idx === index) {
                    opt.classList.add('active');
                    opt.setAttribute('aria-selected', 'true');
                    parishLookupInput.setAttribute('aria-activedescendant', opt.id);
                    opt.scrollIntoView({ block: 'nearest' });
                } else {
                    opt.classList.remove('active');
                    opt.setAttribute('aria-selected', 'false');
                }
            });
            activeIndex = index;
        }

        function buildMetaBadge(text, extraClass) {
            const badge = document.createElement('span');
            badge.className = 'badge border border-secondary text-body-secondary fw-normal' + (extraClass ? ' ' + extraClass : '');
            badge.textContent = text;
            return badge;
        }

        function appendHighlightedText(parent, text, rawTokens) {
            const source = String(text || '');
            if (!source || !rawTokens || rawTokens.length === 0) {
                parent.appendChild(document.createTextNode(source));
                return;
            }

            const escaped = rawTokens
                .filter((tok) => tok.length >= 2)
                .map((tok) => tok.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));

            if (escaped.length === 0) {
                parent.appendChild(document.createTextNode(source));
                return;
            }

            const pattern = new RegExp('(' + escaped.join('|') + ')', 'gi');
            let lastIndex = 0;
            let match;

            while ((match = pattern.exec(source)) !== null) {
                if (match.index > lastIndex) {
                    parent.appendChild(document.createTextNode(source.slice(lastIndex, match.index)));
                }
                const mark = document.createElement('mark');
                mark.className = 'register-parish-mark';
                mark.textContent = match[0];
                parent.appendChild(mark);
                lastIndex = pattern.lastIndex;
                if (match[0].length === 0) {
                    break;
                }
            }

            if (lastIndex < source.length) {
                parent.appendChild(document.createTextNode(source.slice(lastIndex)));
            }
        }

        function selectParish(item) {
            cancelPendingSearch();
            const currentTyped = (parishLookupInput.value || '').trim();
            if (currentTyped !== '') {
                lastSearchQuery = currentTyped;
            }

            parishIdInput.value = String(item.id);
            parishLookupInput.value = item.label || item.name || '';
            parishLookupInput.required = false;
            parishLookupInput.classList.remove('is-invalid');
            parishLookupInput.setCustomValidity('');
            if (parishError) {
                parishError.textContent = '';
            }

            selectedParishName.textContent = item.name || '';

            const address = String(item.address_line || '').trim();
            if (address !== '') {
                selectedParishAddress.textContent = address;
                selectedParishAddressRow.classList.remove('d-none');
            } else {
                selectedParishAddress.textContent = '';
                selectedParishAddressRow.classList.add('d-none');
            }

            selectedParishMeta.replaceChildren();
            const dioceseText = formatDiocese(item.diocese_name || '');
            if (dioceseText !== '') {
                selectedParishMeta.appendChild(buildMetaBadge(dioceseText, ''));
            }
            const provinceText = formatProvince(item.province_name || '');
            if (provinceText !== '') {
                selectedParishMeta.appendChild(buildMetaBadge(provinceText, ''));
            }
            if (item.parish_ueid) {
                selectedParishMeta.appendChild(buildMetaBadge(item.parish_ueid, 'font-monospace'));
            }

            closeDropdown();
            closeDioceseDropdown();
            parishSearchArea.classList.add('d-none');
            selectedParishCard.classList.remove('d-none');
        }

        function clearSelection(focusSearch) {
            cancelPendingSearch();
            parishIdInput.value = '';
            parishLookupInput.value = lastSearchQuery;
            parishLookupInput.required = true;
            parishLookupInput.classList.remove('is-invalid');
            parishLookupInput.setCustomValidity('');
            selectedParishCard.classList.add('d-none');
            parishSearchArea.classList.remove('d-none');

            if (focusSearch) {
                parishLookupInput.focus();
                if (lastSearchQuery !== '') {
                    parishLookupInput.select();
                }
                triggerSearch(true);
            }
        }

        function renderResults(parishes, totalMatches, truncated) {
            currentItems = Array.isArray(parishes) ? parishes : [];
            activeIndex = -1;
            parishListbox.replaceChildren();

            if (currentItems.length === 0) {
                setStatus(i18n.noResults, false, false);
                return;
            }

            const rawQuery = (parishLookupInput.value || '').trim();
            const rawTokens = rawQuery.split(/[\s,]+/).filter(Boolean);
            const normQuery = normalizeText(rawQuery);

            currentItems.forEach((item, index) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.id = 'registerParishOption-' + index;
                button.setAttribute('role', 'option');
                button.setAttribute('aria-selected', 'false');
                button.className = 'list-group-item list-group-item-action text-start py-2';

                const topRow = document.createElement('div');
                topRow.className = 'd-flex justify-content-between align-items-start gap-2';

                const nameSpan = document.createElement('span');
                nameSpan.className = 'fw-semibold';
                appendHighlightedText(nameSpan, item.name || '', rawTokens);
                topRow.appendChild(nameSpan);

                if (item.parish_ueid) {
                    const ueidBadge = document.createElement('span');
                    ueidBadge.className = 'badge border border-secondary text-body-secondary fw-normal font-monospace flex-shrink-0';
                    ueidBadge.textContent = item.parish_ueid;
                    topRow.appendChild(ueidBadge);
                }

                button.appendChild(topRow);

                const geoParts = [];
                const geoLine = String(item.address_line || item.location || '').trim();
                if (geoLine !== '') {
                    geoParts.push(geoLine);
                }
                const county = String(item.county || '').trim();
                if (county !== '' && normQuery !== '' && normalizeText(county) !== '' &&
                    normQuery.includes(normalizeText(county)) &&
                    !normalizeText(geoLine).includes(normalizeText(county))) {
                    geoParts.push(county);
                }
                const geoText = geoParts.join(' \u00b7 ');
                const dioceseText = formatDiocese(item.diocese_name || '');

                if (geoText !== '' || dioceseText !== '') {
                    const subRow = document.createElement('div');
                    subRow.className = 'small text-body-secondary mt-1';

                    if (geoText !== '') {
                        const pin = document.createElement('i');
                        pin.className = 'bi bi-geo-alt me-1';
                        pin.setAttribute('aria-hidden', 'true');
                        subRow.appendChild(pin);
                        appendHighlightedText(subRow, geoText, rawTokens);
                    }

                    if (dioceseText !== '') {
                        if (geoText !== '') {
                            subRow.appendChild(document.createTextNode(' \u00b7 '));
                        }
                        appendHighlightedText(subRow, dioceseText, rawTokens);
                    }

                    button.appendChild(subRow);
                }

                button.addEventListener('mousedown', function (event) {
                    event.preventDefault();
                });

                button.addEventListener('click', function () {
                    selectParish(item);
                });

                parishListbox.appendChild(button);
            });

            parishListbox.classList.remove('d-none');

            if (truncated) {
                const msg = i18n.showingTruncated
                    .replace('{shown}', String(currentItems.length))
                    .replace('{total}', String(totalMatches));
                setStatus(msg, false, true);
            } else {
                setStatus('', false, true);
            }
        }

        function filterInitialParishes(query, dioceseId) {
            const normQuery = normalizeText(query);
            const queryDigits = normalizeDigits(query);
            const tokens = normQuery ? normQuery.split(' ').filter(Boolean) : [];
            const isUeidLike = /^[\d\-\s]+$/.test(query.trim()) && queryDigits.length >= (dioceseId ? 2 : minNumericDigits);

            const scored = [];
            initialParishes.forEach((item) => {
                if (dioceseId && String(item.diocese_id || '') !== String(dioceseId)) {
                    return;
                }
                const ueidDigits = normalizeDigits(item.parish_ueid || '');
                if (tokens.length === 0) {
                    scored.push({ score: 100, item: item });
                    return;
                }

                const normName = normalizeText(item.name || '');
                const stateCode = stateCodeFor(normalizeText(item.state || ''));
                // Match each address group on its own so one query never pairs fields
                // from the physical and mailing addresses.
                const groups = Array.isArray(item.search_groups) && item.search_groups.length > 0
                    ? item.search_groups
                    : [''];

                const allMatch = groups.some((groupTerms) => {
                    const haystack = normalizeText([
                        item.name,
                        groupTerms,
                        item.diocese_name,
                        item.province_name,
                        ueidDigits,
                    ].join(' '));
                    const words = new Set(haystack.split(' ').filter(Boolean));

                    return tokens.every((tok) => {
                        if (tok.length <= 2) {
                            if (words.has(tok)) {
                                return true;
                            }
                            for (const w of words) {
                                if (w.startsWith(tok)) {
                                    return true;
                                }
                            }
                            return false;
                        }
                        if (haystack.includes(tok)) {
                            return true;
                        }
                        if (tok.length >= 4 && tok.endsWith('s')) {
                            return words.has(tok.slice(0, -1));
                        }
                        return false;
                    });
                });

                if (!allMatch && !(isUeidLike && ueidDigits.includes(queryDigits))) {
                    return;
                }

                let score = 100;
                if (queryDigits && ueidDigits === queryDigits) {
                    score = 1000;
                } else if (normName === normQuery) {
                    score = 800;
                } else if (stateCode !== '' && normQuery === stateCode) {
                    score = 700;
                } else if (normName.startsWith(normQuery)) {
                    score = 600;
                } else if (tokens.every((tok) => normName.includes(tok))) {
                    score = 400;
                }
                scored.push({ score: score, item: item });
            });

            scored.sort((a, b) => {
                if (a.score !== b.score) {
                    return b.score - a.score;
                }
                return String(a.item.name || '').localeCompare(String(b.item.name || ''));
            });

            const ordered = scored.map((entry) => entry.item);
            renderResults(ordered.slice(0, 20), ordered.length, ordered.length > 20);
        }

        function fetchParishes(query, dioceseId) {
            cancelPendingSearch();
            activeController = typeof AbortController === 'function' ? new AbortController() : null;
            const requestController = activeController;

            setStatus(i18n.searching, false, false);

            const params = new URLSearchParams();
            if (query !== '') {
                params.set('q', query);
            }
            if (dioceseId) {
                params.set('diocese_id', String(dioceseId));
            }
            params.set('limit', '20');

            const separator = parishSearchUrl.includes('?') ? '&' : '?';
            const fetchOptions = {
                method: 'GET',
                credentials: 'same-origin',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                },
            };
            if (requestController) {
                fetchOptions.signal = requestController.signal;
            }

            fetch(parishSearchUrl + separator + params.toString(), fetchOptions)
                .then(function (response) {
                    if (response.status === 429) {
                        throw new Error('RATE_LIMITED');
                    }
                    if (!response.ok) {
                        throw new Error('HTTP_' + response.status);
                    }
                    return response.json();
                })
                .then(function (data) {
                    if (requestController && activeController !== requestController) {
                        return;
                    }
                    activeController = null;
                    renderResults(data.parishes || [], Number(data.total_matches || 0), Boolean(data.truncated));
                })
                .catch(function (error) {
                    if (error && error.name === 'AbortError') {
                        return;
                    }
                    if (requestController && activeController !== requestController) {
                        return;
                    }
                    activeController = null;
                    if (error && error.message === 'RATE_LIMITED') {
                        setStatus(i18n.rateLimited, true, false);
                        return;
                    }
                    setStatus(i18n.searchError, true, false);
                });
        }

        function triggerSearch(immediate) {
            const query = (parishLookupInput.value || '').trim();
            const dioceseId = selectedDioceseId;
            lastSearchQuery = query;

            const digits = normalizeDigits(query);
            const isNumericOnly = query !== '' && /^[\d\-\s]+$/.test(query);
            const minUeidDigits = dioceseId ? 2 : minNumericDigits;
            const isUeidLike = isNumericOnly && digits.length >= minUeidDigits;
            const normLen = normalizeText(query).length;

            if (hasPreloadedParishes) {
                cancelPendingSearch();
                if (query === '') {
                    filterInitialParishes(query, dioceseId);
                    return;
                }
                if (!dioceseId && isNumericOnly && !isUeidLike) {
                    setStatus(i18n.typeMoreDigits, false, false);
                    return;
                }
                filterInitialParishes(query, dioceseId);
                return;
            }

            if (!dioceseId && !isUeidLike && (isNumericOnly || normLen < minQueryChars)) {
                cancelPendingSearch();
                if (normLen > 0) {
                    setStatus(isNumericOnly ? i18n.typeMoreDigits : i18n.typeMore, false, false);
                } else {
                    closeDropdown();
                }
                return;
            }

            cancelPendingSearch();
            debounceTimer = setTimeout(function () {
                debounceTimer = null;
                fetchParishes(query, dioceseId);
            }, immediate ? 0 : 200);
        }

        emailInput.addEventListener('input', syncUsername);

        if (changeParishBtn) {
            changeParishBtn.addEventListener('click', function () {
                clearSelection(true);
            });
        }

        if (hasDiocesePicker) {
            dioceseLookupInput.addEventListener('focus', filterDioceseOptionsExclusively);
            dioceseLookupInput.addEventListener('input', filterDioceseOptionsExclusively);

            dioceseLookupInput.addEventListener('keydown', function (event) {
                const isOpen = !dioceseDropdown.classList.contains('d-none') && currentDioceseItems.length > 0;

                if (event.key === 'ArrowDown') {
                    event.preventDefault();
                    if (!isOpen) {
                        filterDioceseOptionsExclusively();
                        return;
                    }
                    const next = dioceseActiveIndex + 1 >= currentDioceseItems.length ? 0 : dioceseActiveIndex + 1;
                    setActiveDioceseOption(next);
                } else if (event.key === 'ArrowUp') {
                    if (!isOpen) {
                        return;
                    }
                    event.preventDefault();
                    const prev = dioceseActiveIndex <= 0 ? currentDioceseItems.length - 1 : dioceseActiveIndex - 1;
                    setActiveDioceseOption(prev);
                } else if (event.key === 'Enter') {
                    if (isOpen) {
                        event.preventDefault();
                        if (dioceseActiveIndex >= 0 && currentDioceseItems[dioceseActiveIndex]) {
                            selectDiocese(currentDioceseItems[dioceseActiveIndex]);
                        } else if (currentDioceseItems.length === 1) {
                            selectDiocese(currentDioceseItems[0]);
                        } else {
                            setActiveDioceseOption(0);
                        }
                    }
                } else if (event.key === 'Escape') {
                    if (!dioceseDropdown.classList.contains('d-none')) {
                        event.preventDefault();
                        closeDioceseDropdown();
                    }
                }
            });

            if (changeDioceseBtn) {
                changeDioceseBtn.addEventListener('click', function () {
                    clearDioceseSelection(true);
                });
            }
        }

        parishLookupInput.addEventListener('focus', function () {
            closeDioceseDropdown();
            if (hasPreloadedParishes || selectedDioceseId !== '' || (parishLookupInput.value || '').trim() !== '') {
                triggerSearch(true);
            }
        });

        parishLookupInput.addEventListener('input', function () {
            closeDioceseDropdown();
            parishIdInput.value = '';
            parishLookupInput.required = true;
            parishLookupInput.classList.remove('is-invalid');
            parishLookupInput.setCustomValidity('');
            triggerSearch(false);
        });

        parishLookupInput.addEventListener('keydown', function (event) {
            const isOpen = !parishDropdown.classList.contains('d-none') && currentItems.length > 0;

            if (event.key === 'ArrowDown') {
                event.preventDefault();
                if (!isOpen) {
                    triggerSearch(true);
                    return;
                }
                const next = activeIndex + 1 >= currentItems.length ? 0 : activeIndex + 1;
                setActiveOption(next);
            } else if (event.key === 'ArrowUp') {
                if (!isOpen) {
                    return;
                }
                event.preventDefault();
                const prev = activeIndex <= 0 ? currentItems.length - 1 : activeIndex - 1;
                setActiveOption(prev);
            } else if (event.key === 'Enter') {
                if (isOpen) {
                    event.preventDefault();
                    if (activeIndex >= 0 && currentItems[activeIndex]) {
                        selectParish(currentItems[activeIndex]);
                    } else if (currentItems.length === 1) {
                        selectParish(currentItems[0]);
                    } else {
                        setActiveOption(0);
                    }
                }
            } else if (event.key === 'Escape') {
                if (!parishDropdown.classList.contains('d-none')) {
                    event.preventDefault();
                    closeDropdown();
                }
            }
        });

        parishSearchArea.addEventListener('focusout', function (event) {
            const nextFocused = event.relatedTarget;
            if (!nextFocused || !parishSearchArea.contains(nextFocused)) {
                closeDropdown();
                closeDioceseDropdown();
            }
        });

        document.addEventListener('click', function (event) {
            if (!parishSearchArea.contains(event.target) &&
                (!changeParishBtn || !changeParishBtn.contains(event.target))) {
                closeDropdown();
                closeDioceseDropdown();
            }
        });

        document.querySelectorAll('.password-toggle-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const targetId = btn.getAttribute('data-target');
                const input = targetId ? document.getElementById(targetId) : null;
                const icon = btn.querySelector('i');
                if (!input || !icon) {
                    return;
                }
                const showing = input.type === 'text';
                input.type = showing ? 'password' : 'text';
                icon.className = showing ? 'bi bi-eye' : 'bi bi-eye-slash';
                btn.setAttribute('aria-label', showing ? i18n.showPassword : i18n.hidePassword);
                btn.setAttribute('aria-pressed', showing ? 'false' : 'true');
                input.focus();
            });
        });

        form.addEventListener('submit', function (event) {
            syncUsername();

            if (!parishIdInput.value) {
                event.preventDefault();
                selectedParishCard.classList.add('d-none');
                parishSearchArea.classList.remove('d-none');
                parishLookupInput.required = true;
                parishLookupInput.classList.add('is-invalid');
                parishLookupInput.setCustomValidity(i18n.selectionRequired);
                if (parishError) {
                    parishError.textContent = i18n.selectionRequired;
                }
                parishLookupInput.reportValidity();
                parishLookupInput.focus();
                return;
            }

            parishLookupInput.setCustomValidity('');
        });

        syncUsername();
        if (initialSelectedParish && initialSelectedParish.id) {
            selectParish(initialSelectedParish);
        }
    })();
</script>
<?= $this->endSection() ?>
