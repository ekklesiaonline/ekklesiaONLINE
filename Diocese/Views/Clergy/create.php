<?= $this->extend('Diocese\Views\layouts/main') ?>

<?= $this->section('content') ?>

<div class="d-flex justify-content-start align-items-center mb-3">
    <a href="<?= base_url('diocese/clergy') ?>" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left" aria-hidden="true"></i> <?= lang('Clergy.backToClergy') ?>
    </a>
</div>

<div class="card">
    <div class="card-body">
        <p class="text-muted"><?= lang('Clergy.createHelp') ?></p>
        <form action="<?= base_url('diocese/clergy/store') ?>" method="post">
            <?= csrf_field() ?>

            <div class="row">
                <div class="col-md-4 mb-3">
                    <label for="first_name" class="form-label"><?= lang('Clergy.firstName') ?> <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="first_name" name="first_name" value="<?= esc(old('first_name')) ?>" required>
                </div>
                <div class="col-md-4 mb-3">
                    <label for="middle_name" class="form-label"><?= lang('Clergy.middleName') ?></label>
                    <input type="text" class="form-control" id="middle_name" name="middle_name" value="<?= esc(old('middle_name')) ?>">
                </div>
                <div class="col-md-4 mb-3">
                    <label for="last_name" class="form-label"><?= lang('Clergy.lastName') ?> <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="last_name" name="last_name" value="<?= esc(old('last_name')) ?>" required>
                </div>
            </div>

            <div class="row">
                <div class="col-md-6 mb-3">
                    <label for="email" class="form-label"><?= lang('Clergy.email') ?> <span class="text-danger">*</span></label>
                    <input type="email" class="form-control" id="email" name="email" value="<?= esc(old('email')) ?>" required>
                    <small class="text-muted d-block mt-1"><?= lang('Clergy.emailInviteHelp') ?></small>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label"><?= lang('Clergy.diocese') ?></label>
                    <input type="text" class="form-control" value="<?= esc($diocese['name'] ?? '') ?>" disabled>
                    <small class="text-muted d-block mt-1"><?= lang('Clergy.dioceseImplicitHelp') ?></small>
                </div>
            </div>

            <div class="mb-3">
                <label class="form-label d-block"><?= lang('Clergy.expectedOrder') ?> <span class="text-danger">*</span></label>
                <div class="d-flex flex-wrap gap-3" role="radiogroup" aria-label="<?= esc(lang('Clergy.expectedOrder'), 'attr') ?>">
                    <?php foreach (['deacon', 'priest', 'bishop'] as $orderOption): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="expected_order" id="expected_order_<?= esc($orderOption, 'attr') ?>" value="<?= esc($orderOption, 'attr') ?>" <?= old('expected_order') === $orderOption ? 'checked' : '' ?> required>
                            <label class="form-check-label" for="expected_order_<?= esc($orderOption, 'attr') ?>"><?= lang('Clergy.order.' . $orderOption) ?></label>
                        </div>
                    <?php endforeach; ?>
                </div>
                <small class="text-muted d-block mt-1"><?= lang('Clergy.expectedOrderHelp') ?></small>
            </div>

            <div class="mb-3">
                <label for="person_search" class="form-label"><?= lang('Clergy.linkExistingPerson') ?></label>
                <input type="text" class="form-control" id="person_search" autocomplete="off" placeholder="<?= esc(lang('Clergy.linkExistingPersonHelp')) ?>">
                <input type="hidden" id="person_id" name="person_id" value="<?= esc(old('person_id')) ?>">
                <div id="person_results" class="list-group mt-1 d-none"></div>
                <div id="person_selected" class="mt-1 d-none"></div>
            </div>

            <button type="submit" class="btn btn-outline-primary"><i class="bi bi-envelope-paper" aria-hidden="true"></i> <?= lang('Clergy.btnSendInvitation') ?></button>
        </form>
    </div>
</div>

<div class="card mt-4">
    <div class="card-header">
        <h5 class="mb-0"><?= esc(lang('Clergy.convertCardTitle')) ?></h5>
    </div>
    <div class="card-body">
        <p class="text-muted"><?= esc(lang('Clergy.convertCardHelp')) ?></p>
        <form action="<?= base_url('diocese/clergy/convert') ?>" method="post" id="convertClergyForm">
            <?= csrf_field() ?>

            <div class="mb-3">
                <label for="convert_account_search" class="form-label"><?= esc(lang('Clergy.convertAccountSearchLabel')) ?> <span class="text-danger">*</span></label>
                <input type="text" class="form-control" id="convert_account_search" autocomplete="off" placeholder="<?= esc(lang('Clergy.convertAccountSearchPlaceholder'), 'attr') ?>">
                <input type="hidden" id="convert_user_id" name="user_id" value="<?= esc((string) old('user_id'), 'attr') ?>">
                <div id="convert_account_results" class="list-group mt-1 d-none"></div>
                <div id="convert_account_selected" class="mt-2 d-none"></div>
            </div>

            <div class="mb-3">
                <label class="form-label d-block"><?= esc(lang('Clergy.expectedOrder')) ?> <span class="text-danger">*</span></label>
                <div class="d-flex flex-wrap gap-3" role="radiogroup" aria-label="<?= esc(lang('Clergy.expectedOrder'), 'attr') ?>">
                    <?php foreach (['deacon', 'priest', 'bishop'] as $orderOption): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="expected_order" id="convert_expected_order_<?= esc($orderOption, 'attr') ?>" value="<?= esc($orderOption, 'attr') ?>" <?= old('expected_order') === $orderOption ? 'checked' : '' ?> required>
                            <label class="form-check-label" for="convert_expected_order_<?= esc($orderOption, 'attr') ?>"><?= lang('Clergy.order.' . $orderOption) ?></label>
                        </div>
                    <?php endforeach; ?>
                </div>
                <small class="text-muted d-block mt-1"><?= lang('Clergy.expectedOrderHelp') ?></small>
            </div>

            <div class="mb-3">
                <label for="affiliation_disposition" class="form-label"><?= esc(lang('Clergy.convertDispositionLabel')) ?> <span class="text-danger">*</span></label>
                <select class="form-select" id="affiliation_disposition" name="affiliation_disposition" required>
                    <option value="close_transferred" <?= old('affiliation_disposition', 'close_transferred') === 'close_transferred' ? 'selected' : '' ?>>
                        <?= esc(lang('Clergy.convertDispositionCloseTransferred')) ?>
                    </option>
                    <option value="retain_historical_personal" <?= old('affiliation_disposition') === 'retain_historical_personal' ? 'selected' : '' ?>>
                        <?= esc(lang('Clergy.convertDispositionRetainPersonal')) ?>
                    </option>
                </select>
            </div>

            <div class="mb-3" id="convert_reason_group">
                <label for="disposition_reason" class="form-label"><?= esc(lang('Clergy.convertDispositionReasonLabel')) ?> <span class="text-danger">*</span></label>
                <textarea class="form-control" id="disposition_reason" name="disposition_reason" rows="2" maxlength="500"><?= esc((string) old('disposition_reason')) ?></textarea>
                <small class="text-muted d-block mt-1"><?= esc(lang('Clergy.convertDispositionReasonHelp')) ?></small>
            </div>

            <button type="submit" class="btn btn-outline-primary">
                <i class="bi bi-arrow-right-circle me-1" aria-hidden="true"></i><?= esc(lang('Clergy.btnConvertAccount')) ?>
            </button>
        </form>
    </div>
</div>

<script {csp-script-nonce}>
(function () {
    const input = document.getElementById('person_search');
    const hidden = document.getElementById('person_id');
    const results = document.getElementById('person_results');
    const selected = document.getElementById('person_selected');
    let timer = null;

    if (input && hidden && results && selected) {
        function clearSelection() {
            hidden.value = '';
            selected.classList.add('d-none');
            selected.innerHTML = '';
        }

        input.addEventListener('input', function () {
            clearSelection();
            clearTimeout(timer);
            const q = input.value.trim();
            if (q.length < 2) { results.classList.add('d-none'); return; }
            timer = setTimeout(function () {
                fetch('<?= base_url('diocese/clergy/person-search') ?>?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (res) {
                        const items = (res && res.data) || [];
                        results.innerHTML = '';
                        if (!items.length) { results.classList.add('d-none'); return; }
                        items.forEach(function (p) {
                            const btn = document.createElement('button');
                            btn.type = 'button';
                            btn.className = 'list-group-item list-group-item-action';
                            btn.textContent = p.first_name + ' ' + p.last_name + ' (#' + p.id + ')';
                            btn.addEventListener('click', function () {
                                hidden.value = p.id;
                                const badge = document.createElement('span');
                                badge.className = 'badge border border-success text-success fw-normal';
                                badge.textContent = btn.textContent;
                                selected.replaceChildren(badge);
                                selected.classList.remove('d-none');
                                results.classList.add('d-none');
                            });
                            results.appendChild(btn);
                        });
                        results.classList.remove('d-none');
                    })
                    .catch(function () { results.classList.add('d-none'); });
            }, 250);
        });

        document.addEventListener('click', function (e) {
            if (!results.contains(e.target) && e.target !== input) { results.classList.add('d-none'); }
        });
    }

    const convertInput = document.getElementById('convert_account_search');
    const convertHidden = document.getElementById('convert_user_id');
    const convertResults = document.getElementById('convert_account_results');
    const convertSelected = document.getElementById('convert_account_selected');
    const dispositionSelect = document.getElementById('affiliation_disposition');
    const reasonGroup = document.getElementById('convert_reason_group');
    const reasonInput = document.getElementById('disposition_reason');
    let convertTimer = null;

    if (convertInput && convertHidden && convertResults && convertSelected && dispositionSelect && reasonGroup && reasonInput) {
        function syncReasonVisibility() {
            const isClose = dispositionSelect.value === 'close_transferred';
            reasonGroup.classList.toggle('d-none', !isClose);
            reasonInput.required = isClose;
        }

        dispositionSelect.addEventListener('change', syncReasonVisibility);
        syncReasonVisibility();

        convertInput.addEventListener('input', function () {
            convertHidden.value = '';
            convertSelected.classList.add('d-none');
            convertSelected.innerHTML = '';
            clearTimeout(convertTimer);
            const q = convertInput.value.trim();
            if (q.length < 2) { convertResults.classList.add('d-none'); return; }
            convertTimer = setTimeout(function () {
                fetch('<?= base_url('diocese/clergy/account-search') ?>?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (res) {
                        const items = (res && res.data) || [];
                        convertResults.innerHTML = '';
                        if (!items.length) { convertResults.classList.add('d-none'); return; }
                        items.forEach(function (acc) {
                            const btn = document.createElement('button');
                            btn.type = 'button';
                            btn.className = 'list-group-item list-group-item-action';
                            const fullName = ((acc.first_name || '') + ' ' + (acc.last_name || '')).trim();
                            btn.textContent = (fullName ? fullName + ' · ' : '') + (acc.email || acc.username || ('#' + acc.id));
                            btn.addEventListener('click', function () {
                                convertHidden.value = acc.id;
                                const badge = document.createElement('span');
                                badge.className = 'badge border border-primary text-primary fw-normal me-2';
                                badge.textContent = btn.textContent;
                                const wrapper = document.createElement('div');
                                wrapper.appendChild(badge);
                                const affs = Array.isArray(acc.affiliations) ? acc.affiliations : [];
                                if (affs.length > 0) {
                                    affs.forEach(function (aff) {
                                        const affBadge = document.createElement('span');
                                        affBadge.className = 'badge border border-secondary text-secondary fw-normal me-1';
                                        affBadge.textContent = aff.parish_name + ' (' + aff.membership_status + ')';
                                        wrapper.appendChild(affBadge);
                                    });
                                } else {
                                    const noneBadge = document.createElement('span');
                                    noneBadge.className = 'badge border border-secondary text-secondary fw-normal';
                                    noneBadge.textContent = <?= json_encode(lang('Clergy.convertNoActiveAffiliations')) ?>;
                                    wrapper.appendChild(noneBadge);
                                }
                                convertSelected.replaceChildren(wrapper);
                                convertSelected.classList.remove('d-none');
                                convertResults.classList.add('d-none');
                            });
                            convertResults.appendChild(btn);
                        });
                        convertResults.classList.remove('d-none');
                    })
                    .catch(function () { convertResults.classList.add('d-none'); });
            }, 250);
        });

        document.addEventListener('click', function (e) {
            if (!convertResults.contains(e.target) && e.target !== convertInput) { convertResults.classList.add('d-none'); }
        });
    }
})();
</script>

<?= $this->endSection() ?>
