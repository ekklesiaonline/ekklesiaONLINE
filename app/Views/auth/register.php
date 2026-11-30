<?= $this->extend(config('Auth')->views['layout']) ?>

<?= $this->section('title') ?><?= esc(lang('Auth.register')) ?><?= $this->endSection() ?>

<?= $this->section('pageStyles') ?>
<style {csp-style-nonce}>
    .register-parish-listbox {
        max-height: 20rem;
        overflow-y: auto;
        z-index: 1050;
    }

    .register-parish-listbox .list-group-item.active {
        z-index: 2;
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

$selectedId = is_array($selectedParish) ? (string) ($selectedParish['id'] ?? '') : '';
$selectedName = is_array($selectedParish) ? (string) ($selectedParish['name'] ?? '') : '';
$selectedAddress = is_array($selectedParish) ? (string) ($selectedParish['address_line'] ?? '') : '';
$selectedDiocese = is_array($selectedParish) ? $formatDioceseLabel((string) ($selectedParish['diocese_name'] ?? ''), (string) lang('Auth.parishDiocesePrefix')) : '';
$selectedProvince = is_array($selectedParish) ? (string) ($selectedParish['province_name'] ?? '') : '';
$selectedUeid = is_array($selectedParish) ? (string) ($selectedParish['parish_ueid'] ?? '') : '';
?>
<div class="container d-flex justify-content-center p-5">
    <div class="card col-12 col-md-6 shadow-sm">
        <div class="card-body p-4">
            <h4 class="mb-1"><?= esc(lang('Auth.registerHeading')) ?></h4>
            <p class="text-body-secondary small mb-4"><?= esc(lang('Auth.registerSubheading')) ?></p>

            <?php if (session('error') !== null): ?>
                <div class="alert alert-danger" role="alert"><?= esc((string) session('error')) ?></div>
            <?php elseif (session('errors') !== null): ?>
                <div class="alert alert-danger" role="alert">
                    <?php if (is_array(session('errors'))): ?>
                        <?php foreach (session('errors') as $error): ?>
                            <?= esc((string) $error) ?><br>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <?= esc((string) session('errors')) ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <form action="<?= esc(url_to('register'), 'attr') ?>" method="post" id="selfRegisterForm">
                <?= csrf_field() ?>

                <input type="hidden" name="username" id="registerUsername" value="<?= esc((string) old('username'), 'attr') ?>">
                <input type="hidden" id="registerParish" name="parish_id" value="<?= esc($selectedId, 'attr') ?>">

                <div class="mb-3">
                    <div id="selectedParishCard" class="card border-primary-subtle bg-body-tertiary<?= $selectedId !== '' ? '' : ' d-none' ?>">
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
                                            <span class="badge border border-secondary text-body-secondary fw-normal"><?= esc(lang('Auth.parishProvincePrefix') . ': ' . $selectedProvince) ?></span>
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
                            <select class="form-select form-select-sm mb-2" id="registerDioceseFilter" aria-label="<?= esc(lang('Auth.parishFilterDiocese'), 'attr') ?>">
                                <option value=""><?= esc(lang('Auth.parishAllDioceses')) ?></option>
                                <?php foreach ($dioceses as $diocese): ?>
                                    <option value="<?= esc((string) ($diocese['id'] ?? ''), 'attr') ?>"><?= esc((string) ($diocese['name'] ?? '')) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php endif; ?>

                        <div class="position-relative">
                            <div class="form-floating">
                                <input
                                    type="text"
                                    class="form-control"
                                    id="registerParishLookup"
                                    role="combobox"
                                    aria-autocomplete="list"
                                    aria-expanded="false"
                                    aria-controls="registerParishListbox"
                                    aria-describedby="registerParishHelp"
                                    autocomplete="off"
                                    placeholder="<?= esc(lang('Auth.parishSearchPlaceholder'), 'attr') ?>"
                                    value="<?= esc(is_array($selectedParish) ? (string) ($selectedParish['label'] ?? '') : '', 'attr') ?>"
                                >
                                <label for="registerParishLookup"><?= esc(lang('Auth.parish')) ?></label>
                            </div>
                            <div id="registerParishListbox" role="listbox" class="list-group shadow-sm position-absolute w-100 mt-1 d-none register-parish-listbox"></div>
                        </div>
                        <div id="registerParishHelp" class="form-text"><?= esc(lang('Auth.parishSearchHelp')) ?></div>
                    </div>
                </div>

                <div class="form-floating mb-3">
                    <input type="email" class="form-control" id="registerEmail" name="email" inputmode="email" autocomplete="email" placeholder="<?= esc(lang('Auth.email'), 'attr') ?>" value="<?= esc((string) old('email'), 'attr') ?>" required>
                    <label for="registerEmail"><?= esc(lang('Auth.email')) ?></label>
                </div>

                <div class="input-group mb-3">
                    <div class="form-floating">
                        <input type="password" class="form-control" id="registerPassword" name="password" autocomplete="new-password" placeholder="<?= esc(lang('Auth.password'), 'attr') ?>" required>
                        <label for="registerPassword"><?= esc(lang('Auth.password')) ?></label>
                    </div>
                    <button type="button" class="btn btn-outline-secondary password-toggle-btn" data-target="registerPassword" aria-label="<?= esc(lang('Auth.showPassword'), 'attr') ?>" aria-pressed="false">
                        <i class="bi bi-eye" aria-hidden="true"></i>
                    </button>
                </div>

                <div class="input-group mb-4">
                    <div class="form-floating">
                        <input type="password" class="form-control" id="registerPasswordConfirm" name="password_confirm" autocomplete="new-password" placeholder="<?= esc(lang('Auth.passwordConfirm'), 'attr') ?>" required>
                        <label for="registerPasswordConfirm"><?= esc(lang('Auth.passwordConfirm')) ?></label>
                    </div>
                    <button type="button" class="btn btn-outline-secondary password-toggle-btn" data-target="registerPasswordConfirm" aria-label="<?= esc(lang('Auth.showPassword'), 'attr') ?>" aria-pressed="false">
                        <i class="bi bi-eye" aria-hidden="true"></i>
                    </button>
                </div>

                <div class="d-grid">
                    <button type="submit" class="btn btn-primary"><?= esc(lang('Auth.registerButton')) ?></button>
                </div>

                <p class="text-center mt-3 mb-0"><?= esc(lang('Auth.haveAccount')) ?> <a href="<?= esc(url_to('login'), 'attr') ?>"><?= esc(lang('Auth.login')) ?></a></p>
            </form>
        </div>
    </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('pageScripts') ?>
<script {csp-script-nonce}>
    (function () {
        const emailInput = document.getElementById('registerEmail');
        const usernameInput = document.getElementById('registerUsername');
        const parishIdInput = document.getElementById('registerParish');
        const parishLookupInput = document.getElementById('registerParishLookup');
        const parishListbox = document.getElementById('registerParishListbox');
        const dioceseFilter = document.getElementById('registerDioceseFilter');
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
        const parishSearchUrl = <?= json_encode($parishSearchUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const minQueryChars = <?= (int) $minQueryChars ?>;

        const i18n = {
            selectionRequired: <?= json_encode((string) lang('Auth.parishSelectionRequired'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            diocesePrefix: <?= json_encode((string) lang('Auth.parishDiocesePrefix'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            provincePrefix: <?= json_encode((string) lang('Auth.parishProvincePrefix'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            searching: <?= json_encode((string) lang('Auth.parishSearching'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            noResults: <?= json_encode((string) lang('Auth.parishNoResults'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            typeMore: <?= json_encode((string) lang('Auth.parishTypeMore'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            showingTruncated: <?= json_encode((string) lang('Auth.parishShowingTruncated'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            searchError: <?= json_encode((string) lang('Auth.parishSearchError'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            rateLimited: <?= json_encode((string) lang('Auth.parishRateLimited'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            showPassword: <?= json_encode((string) lang('Auth.showPassword'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            hidePassword: <?= json_encode((string) lang('Auth.hidePassword'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        };

        let currentItems = [];
        let activeIndex = -1;
        let debounceTimer = null;
        let activeController = null;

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
            base = base.replace(/[^a-z0-9\u00c0-\u024f]+/gi, ' ');
            return base.trim();
        }

        function normalizeDigits(text) {
            return String(text || '').replace(/\D+/g, '');
        }

        const US_STATE_TO_CODE = {
            alabama: 'al',
            alaska: 'ak',
            arizona: 'az',
            arkansas: 'ar',
            california: 'ca',
            colorado: 'co',
            connecticut: 'ct',
            delaware: 'de',
            'district of columbia': 'dc',
            florida: 'fl',
            georgia: 'ga',
            hawaii: 'hi',
            idaho: 'id',
            illinois: 'il',
            indiana: 'in',
            iowa: 'ia',
            kansas: 'ks',
            kentucky: 'ky',
            louisiana: 'la',
            maine: 'me',
            maryland: 'md',
            massachusetts: 'ma',
            michigan: 'mi',
            minnesota: 'mn',
            mississippi: 'ms',
            missouri: 'mo',
            montana: 'mt',
            nebraska: 'ne',
            nevada: 'nv',
            'new hampshire': 'nh',
            'new jersey': 'nj',
            'new mexico': 'nm',
            'new york': 'ny',
            'north carolina': 'nc',
            'north dakota': 'nd',
            ohio: 'oh',
            oklahoma: 'ok',
            oregon: 'or',
            pennsylvania: 'pa',
            'rhode island': 'ri',
            'south carolina': 'sc',
            'south dakota': 'sd',
            tennessee: 'tn',
            texas: 'tx',
            utah: 'ut',
            vermont: 'vt',
            virginia: 'va',
            washington: 'wa',
            'west virginia': 'wv',
            wisconsin: 'wi',
            wyoming: 'wy',
            'puerto rico': 'pr',
            'virgin islands': 'vi',
            guam: 'gu',
            'american samoa': 'as',
            'northern mariana islands': 'mp',
        };
        const US_STATE_CODES = new Set(Object.values(US_STATE_TO_CODE));

        function matchesToken(token, haystack, words) {
            if (!token) {
                return true;
            }
            if (US_STATE_CODES.has(token)) {
                return words.has(token);
            }
            if (haystack.includes(token)) {
                return true;
            }
            if (token.length >= 4 && token.endsWith('s')) {
                return words.has(token.slice(0, -1));
            }
            return false;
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

        function openListbox() {
            parishListbox.classList.remove('d-none');
            parishLookupInput.setAttribute('aria-expanded', 'true');
        }

        function closeListbox() {
            parishListbox.classList.add('d-none');
            parishLookupInput.setAttribute('aria-expanded', 'false');
            parishLookupInput.removeAttribute('aria-activedescendant');
            activeIndex = -1;
        }

        function showStatusRow(message, isError) {
            currentItems = [];
            activeIndex = -1;
            parishListbox.replaceChildren();

            const row = document.createElement('div');
            row.className = 'list-group-item small ' + (isError ? 'text-danger' : 'text-body-secondary');
            row.textContent = message;
            parishListbox.appendChild(row);
            openListbox();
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

        function selectParish(item) {
            parishIdInput.value = String(item.id);
            parishLookupInput.value = item.label || item.name || '';
            parishLookupInput.setCustomValidity('');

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
            if (item.province_name) {
                selectedParishMeta.appendChild(buildMetaBadge(i18n.provincePrefix + ': ' + item.province_name, ''));
            }
            if (item.parish_ueid) {
                selectedParishMeta.appendChild(buildMetaBadge(item.parish_ueid, 'font-monospace'));
            }

            closeListbox();
            parishSearchArea.classList.add('d-none');
            selectedParishCard.classList.remove('d-none');
        }

        function clearSelection(focusSearch) {
            parishIdInput.value = '';
            parishLookupInput.value = '';
            parishLookupInput.setCustomValidity('');
            selectedParishCard.classList.add('d-none');
            parishSearchArea.classList.remove('d-none');

            if (focusSearch) {
                parishLookupInput.focus();
                triggerSearch(true);
            }
        }

        function renderResults(parishes, totalMatches, truncated) {
            currentItems = Array.isArray(parishes) ? parishes : [];
            activeIndex = -1;
            parishListbox.replaceChildren();

            if (currentItems.length === 0) {
                showStatusRow(i18n.noResults, false);
                return;
            }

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
                nameSpan.textContent = item.name || '';
                topRow.appendChild(nameSpan);

                if (item.parish_ueid) {
                    const ueidBadge = document.createElement('span');
                    ueidBadge.className = 'badge border border-secondary text-body-secondary fw-normal font-monospace flex-shrink-0';
                    ueidBadge.textContent = item.parish_ueid;
                    topRow.appendChild(ueidBadge);
                }

                button.appendChild(topRow);

                const geoParts = [];
                if (item.street) {
                    geoParts.push(item.street);
                }
                if (item.location) {
                    geoParts.push(item.location);
                }
                const geoText = geoParts.join(', ');
                const dioceseText = formatDiocese(item.diocese_name || '');

                if (geoText !== '' || dioceseText !== '') {
                    const subRow = document.createElement('div');
                    subRow.className = 'small text-body-secondary mt-1';

                    if (geoText !== '') {
                        const pin = document.createElement('i');
                        pin.className = 'bi bi-geo-alt me-1';
                        pin.setAttribute('aria-hidden', 'true');
                        subRow.appendChild(pin);
                        subRow.appendChild(document.createTextNode(geoText));
                    }

                    if (dioceseText !== '') {
                        const prefix = geoText !== '' ? ' \u00b7 ' : '';
                        subRow.appendChild(document.createTextNode(prefix + dioceseText));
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

            if (truncated) {
                const footer = document.createElement('div');
                footer.className = 'list-group-item small text-body-secondary bg-body-tertiary';
                footer.textContent = i18n.showingTruncated
                    .replace('{shown}', String(currentItems.length))
                    .replace('{total}', String(totalMatches));
                parishListbox.appendChild(footer);
            }

            openListbox();
        }

        function filterInitialParishes(query, dioceseId) {
            const normQuery = normalizeText(query);
            const queryDigits = normalizeDigits(query);
            const tokens = normQuery ? normQuery.split(' ').filter(Boolean) : [];

            const filtered = initialParishes.filter((item) => {
                if (dioceseId && String(item.diocese_id || '') !== String(dioceseId)) {
                    return false;
                }
                if (tokens.length === 0) {
                    return true;
                }
                const ueidDigits = normalizeDigits(item.parish_ueid || '');
                if (/^[\d\-\s]+$/.test(query.trim()) && queryDigits.length >= 2 && ueidDigits.includes(queryDigits)) {
                    return true;
                }
                const normState = normalizeText(item.state || '');
                const stateCode = US_STATE_TO_CODE[normState] || '';
                const haystack = normalizeText([
                    item.name,
                    item.city,
                    item.state,
                    stateCode,
                    item.county,
                    item.street,
                    item.zip,
                    item.diocese_name,
                    item.province_name,
                    ueidDigits,
                ].join(' '));
                const words = new Set(haystack.split(' ').filter(Boolean));

                return tokens.every((tok) => matchesToken(tok, haystack, words));
            });

            renderResults(filtered.slice(0, 20), filtered.length, filtered.length > 20);
        }

        function fetchParishes(query, dioceseId) {
            if (activeController) {
                activeController.abort();
            }
            activeController = typeof AbortController === 'function' ? new AbortController() : null;

            showStatusRow(i18n.searching, false);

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
            if (activeController) {
                fetchOptions.signal = activeController.signal;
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
                    renderResults(data.parishes || [], Number(data.total_matches || 0), Boolean(data.truncated));
                })
                .catch(function (error) {
                    if (error && error.name === 'AbortError') {
                        return;
                    }
                    if (error && error.message === 'RATE_LIMITED') {
                        showStatusRow(i18n.rateLimited, true);
                        return;
                    }
                    showStatusRow(i18n.searchError, true);
                });
        }

        function triggerSearch(immediate) {
            const query = (parishLookupInput.value || '').trim();
            const dioceseId = dioceseFilter ? dioceseFilter.value : '';

            if (Array.isArray(initialParishes) && initialParishes.length > 0) {
                filterInitialParishes(query, dioceseId);
                return;
            }

            const digits = normalizeDigits(query);
            const isUeidLike = query !== '' && /^[\d\-\s]+$/.test(query) && digits.length >= 2;
            const normLen = normalizeText(query).length;

            if (!dioceseId && !isUeidLike && normLen < minQueryChars) {
                if (normLen > 0) {
                    showStatusRow(i18n.typeMore, false);
                } else {
                    closeListbox();
                }
                return;
            }

            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(function () {
                fetchParishes(query, dioceseId);
            }, immediate ? 0 : 200);
        }

        emailInput.addEventListener('input', syncUsername);

        if (changeParishBtn) {
            changeParishBtn.addEventListener('click', function () {
                clearSelection(true);
            });
        }

        if (dioceseFilter) {
            dioceseFilter.addEventListener('change', function () {
                parishIdInput.value = '';
                parishLookupInput.setCustomValidity('');
                triggerSearch(true);
            });
        }

        parishLookupInput.addEventListener('focus', function () {
            if ((Array.isArray(initialParishes) && initialParishes.length > 0) || (dioceseFilter && dioceseFilter.value)) {
                triggerSearch(true);
            }
        });

        parishLookupInput.addEventListener('input', function () {
            parishIdInput.value = '';
            parishLookupInput.setCustomValidity('');
            triggerSearch(false);
        });

        parishLookupInput.addEventListener('keydown', function (event) {
            const isOpen = !parishListbox.classList.contains('d-none');

            if (event.key === 'ArrowDown') {
                event.preventDefault();
                if (!isOpen) {
                    triggerSearch(true);
                    return;
                }
                if (currentItems.length > 0) {
                    const next = activeIndex + 1 >= currentItems.length ? 0 : activeIndex + 1;
                    setActiveOption(next);
                }
            } else if (event.key === 'ArrowUp') {
                if (!isOpen || currentItems.length === 0) {
                    return;
                }
                event.preventDefault();
                const prev = activeIndex <= 0 ? currentItems.length - 1 : activeIndex - 1;
                setActiveOption(prev);
            } else if (event.key === 'Enter') {
                if (isOpen && currentItems.length > 0) {
                    event.preventDefault();
                    const chosen = activeIndex >= 0 ? currentItems[activeIndex] : (currentItems.length === 1 ? currentItems[0] : null);
                    if (chosen) {
                        selectParish(chosen);
                    }
                }
            } else if (event.key === 'Escape') {
                if (isOpen) {
                    event.preventDefault();
                    closeListbox();
                }
            }
        });

        document.addEventListener('click', function (event) {
            if (changeParishBtn && changeParishBtn.contains(event.target)) {
                return;
            }
            if (!parishSearchArea.contains(event.target)) {
                closeListbox();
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
                parishLookupInput.setCustomValidity(i18n.selectionRequired);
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
