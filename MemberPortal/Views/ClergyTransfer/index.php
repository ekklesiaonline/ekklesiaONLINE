<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>

<?php
$eligible = ! empty($eligibility['eligible']);
$hasOpenTransfer = ! empty($eligibility['open_transfer_id']);
$fromDioceseId = (int) ($eligibility['from_diocese_id'] ?? 0);
?>

<div class="d-flex justify-content-start align-items-center gap-2 mb-3">
    <a href="<?= base_url('me') ?>" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1" aria-hidden="true"></i><?= esc(lang('App.navMyParishLife')) ?>
    </a>
</div>

<div class="row g-3">
    <div class="col-lg-5">
        <div class="card mb-4">
            <div class="card-header">
                <i class="bi bi-envelope-paper me-1" aria-hidden="true"></i><?= lang('Clergy.transferRequestHeading') ?>
            </div>
            <div class="card-body">
                <?php if (! $eligible): ?>
                    <div class="alert alert-warning mb-0" role="alert">
                        <strong><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i><?= lang('Clergy.transferIneligibleTitle') ?></strong>
                        <p class="mb-0 mt-1 small"><?= esc((string) ($eligibility['message'] ?? lang('Clergy.transferRequestFailed'))) ?></p>
                    </div>
                <?php elseif ($hasOpenTransfer): ?>
                    <div class="alert alert-info mb-0" role="alert">
                        <i class="bi bi-info-circle me-1" aria-hidden="true"></i><?= lang('Clergy.transferOpenExistsNotice') ?>
                    </div>
                <?php else: ?>
                    <p class="small text-muted mb-3">
                        <?= esc(lang('Clergy.transferCurrentResidenceLine', [
                            (string) ($from_diocese['name'] ?? ('#' . $fromDioceseId)),
                            lang('Clergy.order.' . (string) ($eligibility['order_code'] ?? 'priest')),
                        ])) ?>
                        <?php if (! empty($eligibility['is_retired'])): ?>
                            <span class="badge border border-secondary text-secondary fw-normal ms-1"><?= lang('Clergy.standing.retired') ?></span>
                        <?php endif; ?>
                    </p>
                    <form id="clergyTransferRequestForm">
                        <div class="mb-3">
                            <label for="toDioceseSelect" class="form-label"><?= lang('Clergy.transferTargetDioceseLabel') ?> <span class="text-danger">*</span></label>
                            <select class="form-select" id="toDioceseSelect" name="to_diocese_id" required>
                                <option value=""><?= lang('App.selectOption') ?></option>
                                <?php foreach ($dioceses as $d): ?>
                                    <?php if ((int) $d['id'] === $fromDioceseId) continue; ?>
                                    <option value="<?= (int) $d['id'] ?>"><?= esc($d['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label for="toParishSelect" class="form-label"><?= lang('Clergy.transferTargetParishLabel') ?></label>
                            <select class="form-select" id="toParishSelect" name="to_parish_id" disabled>
                                <option value=""><?= lang('Clergy.transferTargetParishOptional') ?></option>
                            </select>
                            <div class="form-text"><?= lang('Clergy.transferTargetParishHelp') ?></div>
                        </div>

                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" value="1" id="calledToCureCheck" name="called_to_cure">
                            <label class="form-check-label" for="calledToCureCheck">
                                <?= lang('Clergy.transferCalledToCureLabel') ?>
                            </label>
                            <div class="form-text"><?= lang('Clergy.transferCalledToCureHelp') ?></div>
                        </div>

                        <div class="mb-3">
                            <label for="requestEvidenceInput" class="form-label"><?= lang('Clergy.transferRequestEvidenceLabel') ?></label>
                            <input type="text" class="form-control" id="requestEvidenceInput" name="request_evidence_reference" maxlength="255"
                                placeholder="<?= esc(lang('Clergy.transferRequestEvidencePlaceholder')) ?>">
                        </div>

                        <button type="submit" class="btn btn-outline-primary">
                            <i class="bi bi-send me-1" aria-hidden="true"></i><?= lang('Clergy.transferActionSubmitRequest') ?>
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-clock-history me-1" aria-hidden="true"></i><?= lang('Clergy.transferHistoryHeading') ?></span>
                <span class="badge border border-secondary text-secondary fw-normal"><?= count($transfers) ?></span>
            </div>
            <div class="card-body p-0">
                <?php if ($transfers === []): ?>
                    <div class="p-4 text-center text-muted">
                        <i class="bi bi-inbox fs-3 d-block mb-2" aria-hidden="true"></i>
                        <?= lang('Clergy.transfersEmpty') ?>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th scope="col"><?= lang('Clergy.transferRouteLabel') ?></th>
                                    <th scope="col"><?= lang('Clergy.colStatus') ?></th>
                                    <th scope="col"><?= lang('Clergy.transferDeadlinesLabel') ?></th>
                                    <th scope="col" class="text-end"><?= lang('App.colActions') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($transfers as $t): ?>
                                    <?php
                                    $st = (string) ($t['status_code'] ?? 'requested');
                                    $stColor = match ($st) {
                                        'requested' => 'info',
                                        'issued'    => 'primary',
                                        'on_hold'   => 'warning',
                                        'accepted'  => 'success',
                                        'declined', 'refused', 'void' => 'danger',
                                        default     => 'secondary',
                                    };
                                    $isOpen = in_array($st, ['requested', 'issued', 'on_hold'], true);
                                    ?>
                                    <tr>
                                        <td>
                                            <div class="small fw-semibold">
                                                <?= esc($t['from_diocese_name'] ?? ('#' . (int) $t['from_diocese_id'])) ?>
                                                <i class="bi bi-arrow-right mx-1" aria-hidden="true"></i>
                                                <?= esc($t['to_diocese_name'] ?? ('#' . (int) $t['to_diocese_id'])) ?>
                                            </div>
                                            <?php if (! empty($t['to_parish_name'])): ?>
                                                <small class="text-muted"><?= esc($t['to_parish_name']) ?></small>
                                            <?php endif; ?>
                                            <?php if (! empty($t['intent_acknowledged_at'])): ?>
                                                <div><span class="badge border border-success text-success fw-normal"><?= lang('Clergy.transferIntentAcknowledgedBadge') ?></span></div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge border border-<?= $stColor ?> text-<?= $stColor ?> fw-normal">
                                                <?= esc(lang('Clergy.transferStatus.' . $st)) ?>
                                            </span>
                                        </td>
                                        <td class="small">
                                            <?php if (! empty($t['valid_until']) && in_array($st, ['issued', 'on_hold'], true)): ?>
                                                <div><?= lang('Clergy.transferValidUntil') ?>: <?= esc((string) $t['valid_until']) ?></div>
                                            <?php endif; ?>
                                            <?php if (! empty($t['accept_by']) && in_array($st, ['issued', 'on_hold'], true)): ?>
                                                <div class="text-warning"><?= lang('Clergy.transferAcceptBy') ?>: <?= esc((string) $t['accept_by']) ?></div>
                                            <?php endif; ?>
                                            <?php if (! empty($t['accepted_on'])): ?>
                                                <div class="text-success"><?= lang('Clergy.transferAcceptedOn') ?>: <?= esc((string) $t['accepted_on']) ?></div>
                                            <?php endif; ?>
                                            <?php if ($st === 'accepted'): ?>
                                                <?php if (! empty($t['certificate_issued_on'])): ?>
                                                    <div class="text-success"><?= lang('Clergy.transferCertificateIssuedOn') ?>: <?= esc((string) $t['certificate_issued_on']) ?></div>
                                                <?php else: ?>
                                                    <div><span class="badge border border-warning text-warning fw-normal"><?= lang('Clergy.transferCertificatePendingBadge') ?></span></div>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                            <div class="d-inline-flex gap-1">
                                                <?php if (! empty($t['letters_text']) || ! empty($t['certificate_text'])): ?>
                                                    <button type="button" class="btn btn-outline-secondary btn-sm js-me-view-doc"
                                                        aria-label="<?= esc(lang('Clergy.transferViewCanonicalText')) ?>"
                                                        title="<?= esc(lang('Clergy.transferViewCanonicalText')) ?>"
                                                        data-letters="<?= esc((string) ($t['letters_text'] ?? ''), 'attr') ?>"
                                                        data-certificate="<?= esc((string) ($t['certificate_text'] ?? ''), 'attr') ?>">
                                                        <i class="bi bi-journal-text" aria-hidden="true"></i>
                                                    </button>
                                                <?php endif; ?>
                                                <?php if ($isOpen): ?>
                                                    <button type="button" class="btn btn-outline-danger btn-sm js-withdraw-transfer"
                                                        data-transfer-id="<?= (int) $t['id'] ?>">
                                                        <i class="bi bi-x-circle me-1" aria-hidden="true"></i><?= lang('Clergy.transferActionWithdraw') ?>
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('modals') ?>
<div class="modal fade" id="meCanonicalDocModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><?= lang('Clergy.transferViewCanonicalText') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= esc(lang('App.close')) ?>"></button>
            </div>
            <div class="modal-body">
                <div id="meLettersBlock" class="mb-3 d-none">
                    <h6><?= lang('Clergy.transferLettersHeading') ?></h6>
                    <blockquote class="blockquote small border-start border-3 ps-3" id="meLettersText"></blockquote>
                </div>
                <div id="meCertBlock" class="d-none">
                    <h6><?= lang('Clergy.transferCertificateHeading') ?></h6>
                    <blockquote class="blockquote small border-start border-3 border-success ps-3" id="meCertText"></blockquote>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.close') ?></button>
            </div>
        </div>
    </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script {csp-script-nonce}>
(function () {
    const baseUrl = <?= json_encode(rtrim(base_url('me/clergy-transfer'), '/')) ?>;
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    const csrfHeader = document.querySelector('meta[name="csrf-header"]')?.content ?? 'X-CSRF-TOKEN';
    const errFallback = <?= json_encode(lang('Clergy.transferActionFailed')) ?>;
    const optionalLabel = <?= json_encode(lang('Clergy.transferTargetParishOptional')) ?>;
    const confirmWithdrawMsg = <?= json_encode(lang('Clergy.transferConfirmWithdraw')) ?>;

    function postForm(url, params) {
        const headers = {
            'X-Requested-With': 'XMLHttpRequest',
            'Content-Type': 'application/x-www-form-urlencoded',
        };
        if (csrfMeta) {
            headers[csrfHeader] = csrfMeta.content;
        }
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: headers,
            body: new URLSearchParams(params).toString(),
        }).then(function (r) {
            const newToken = r.headers.get(csrfHeader);
            if (newToken && csrfMeta) {
                csrfMeta.content = newToken;
            }
            return r.json();
        });
    }

    function notifyResult(data) {
        if (data && data.success) {
            if (typeof showAppToast === 'function') {
                showAppToast(data.message || 'Saved', 'success');
            }
            window.location.reload();
        } else {
            const msg = (data && data.message) ? data.message : errFallback;
            if (typeof showAppToast === 'function') {
                showAppToast(msg, 'danger');
            } else {
                alert(msg);
            }
        }
    }

    const dioceseSelect = document.getElementById('toDioceseSelect');
    const parishSelect = document.getElementById('toParishSelect');
    dioceseSelect?.addEventListener('change', function () {
        const dId = dioceseSelect.value;
        parishSelect.innerHTML = '';
        const opt0 = document.createElement('option');
        opt0.value = '';
        opt0.textContent = optionalLabel;
        parishSelect.appendChild(opt0);
        if (!dId) {
            parishSelect.disabled = true;
            return;
        }
        fetch(baseUrl + '/parishes/' + encodeURIComponent(dId), {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        }).then(function (r) { return r.json(); }).then(function (res) {
            (res.data || []).forEach(function (p) {
                const opt = document.createElement('option');
                opt.value = p.id;
                opt.textContent = p.name;
                parishSelect.appendChild(opt);
            });
            parishSelect.disabled = false;
        });
    });

    document.getElementById('clergyTransferRequestForm')?.addEventListener('submit', function (e) {
        e.preventDefault();
        postForm(baseUrl + '/store', {
            to_diocese_id: dioceseSelect.value,
            to_parish_id: parishSelect.value,
            called_to_cure: document.getElementById('calledToCureCheck').checked ? '1' : '0',
            request_evidence_reference: document.getElementById('requestEvidenceInput').value,
        }).then(notifyResult).catch(function () { notifyResult(null); });
    });

    document.querySelectorAll('.js-withdraw-transfer').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (!window.confirm(confirmWithdrawMsg)) {
                return;
            }
            postForm(baseUrl + '/withdraw/' + btn.dataset.transferId, {})
                .then(notifyResult).catch(function () { notifyResult(null); });
        });
    });

    document.querySelectorAll('.js-me-view-doc').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const letters = btn.dataset.letters || '';
            const cert = btn.dataset.certificate || '';
            document.getElementById('meLettersBlock').classList.toggle('d-none', letters === '');
            document.getElementById('meLettersText').textContent = letters;
            document.getElementById('meCertBlock').classList.toggle('d-none', cert === '');
            document.getElementById('meCertText').textContent = cert;
            new bootstrap.Modal(document.getElementById('meCanonicalDocModal')).show();
        });
    });
}());
</script>
<?= $this->endSection() ?>
