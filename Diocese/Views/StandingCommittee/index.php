<?= $this->extend('Diocese\Views\layouts/main') ?>

<?= $this->section('content') ?>

<?php
$authorityType = (string) ($authority['type'] ?? 'none');
$authorityColor = match ($authorityType) {
    'ordinary'           => 'success',
    'standing_committee' => 'warning',
    default              => 'danger',
};
?>

<div class="d-flex justify-content-start align-items-center flex-wrap gap-2 mb-3">
    <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addCommitteeMemberModal">
        <i class="bi bi-person-plus me-1" aria-hidden="true"></i><?= lang('Clergy.standingCommitteeAddMember') ?>
    </button>
    <a href="<?= base_url('diocese/clergy-review/transfers/' . (int) $diocese_id) ?>" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-envelope-paper me-1" aria-hidden="true"></i><?= lang('Clergy.navClergyTransfers') ?>
    </a>
    <span class="badge border border-<?= $authorityColor ?> text-<?= $authorityColor ?> fw-normal ms-auto">
        <?= esc(lang('Clergy.standingCommitteeMajoritySummary', [(int) $threshold, (int) $active_count])) ?>
    </span>
</div>

<div class="alert alert-info mb-3" role="alert">
    <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
    <?= esc(lang('Clergy.standingCommitteeCanonicalInfo')) ?>
</div>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-people me-1" aria-hidden="true"></i><?= esc($diocese['name'] ?? '') ?> — <?= lang('Clergy.standingCommitteeTitle') ?></span>
        <span class="badge border border-secondary text-secondary fw-normal"><?= count($roster) ?></span>
    </div>
    <div class="card-body p-0">
        <?php if ($roster === []): ?>
            <div class="p-4 text-center text-muted">
                <i class="bi bi-people fs-3 d-block mb-2" aria-hidden="true"></i>
                <?= lang('Clergy.standingCommitteeEmpty') ?>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col"><?= lang('Clergy.colName') ?></th>
                            <th scope="col"><?= lang('Clergy.standingCommitteeRoleLabel') ?></th>
                            <th scope="col"><?= lang('Clergy.standingCommitteeClassLabel') ?></th>
                            <th scope="col"><?= lang('Clergy.standingCommitteeTermLabel') ?></th>
                            <th scope="col"><?= lang('Clergy.standingCommitteeElectionRefLabel') ?></th>
                            <th scope="col"><?= lang('Clergy.colStatus') ?></th>
                            <th scope="col" class="text-end"><?= lang('App.colActions') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($roster as $member): ?>
                            <?php
                            $isActive = (int) ($member['active'] ?? 0) === 1 && empty($member['revoked_at']);
                            $statusColor = $isActive ? 'success' : 'secondary';
                            $classColor = ($member['member_class'] ?? '') === 'clerical' ? 'primary' : 'info';
                            $name = trim((string) ($member['first_name'] ?? '') . ' ' . (string) ($member['last_name'] ?? ''));
                            ?>
                            <tr>
                                <td>
                                    <div class="fw-semibold"><?= esc($name !== '' ? $name : ('#' . (int) $member['user_id'])) ?></div>
                                    <small class="text-muted"><?= esc((string) ($member['email'] ?? '')) ?></small>
                                </td>
                                <td><?= esc(lang('Clergy.standingCommitteeRole.' . (string) ($member['role_code'] ?? 'standing_committee_member'))) ?></td>
                                <td>
                                    <span class="badge border border-<?= $classColor ?> text-<?= $classColor ?> fw-normal">
                                        <?= esc(lang('Clergy.standingCommitteeClass.' . (string) ($member['member_class'] ?? 'lay'))) ?>
                                    </span>
                                </td>
                                <td class="small">
                                    <?= esc((string) ($member['started_at'] ?? '—')) ?> — <?= esc((string) ($member['ended_at'] ?? lang('Clergy.termOpenEnded'))) ?>
                                </td>
                                <td class="small"><?= esc((string) ($member['election_evidence_reference'] ?? '—')) ?></td>
                                <td>
                                    <span class="badge border border-<?= $statusColor ?> text-<?= $statusColor ?> fw-normal">
                                        <?= $isActive ? lang('Clergy.statusActive') : lang('Clergy.statusEnded') ?>
                                    </span>
                                </td>
                                <td class="text-end">
                                    <?php if ($isActive): ?>
                                        <button type="button" class="btn btn-outline-danger btn-sm js-open-end-seat"
                                            data-position-id="<?= (int) $member['id'] ?>"
                                            data-member-name="<?= esc($name, 'attr') ?>">
                                            <i class="bi bi-stop-circle me-1" aria-hidden="true"></i><?= lang('Clergy.standingCommitteeEndTerm') ?>
                                        </button>
                                    <?php else: ?>
                                        <span class="text-muted small">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('modals') ?>
<div class="modal fade" id="addCommitteeMemberModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="addCommitteeMemberForm">
                <div class="modal-header">
                    <h5 class="modal-title"><?= lang('Clergy.standingCommitteeAddMember') ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= esc(lang('App.close')) ?>"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="scPersonSearch" class="form-label"><?= lang('Clergy.standingCommitteeSearchUserLabel') ?> <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="scPersonSearch" autocomplete="off"
                            placeholder="<?= esc(lang('Clergy.standingCommitteeSearchUserPlaceholder')) ?>">
                        <input type="hidden" id="scSelectedUserId" name="user_id" required>
                        <div class="list-group mt-1" id="scSearchResults"></div>
                        <div class="form-text" id="scSelectedUserDisplay"></div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="scRoleCode" class="form-label"><?= lang('Clergy.standingCommitteeRoleLabel') ?> <span class="text-danger">*</span></label>
                            <select class="form-select" id="scRoleCode" name="role_code" required>
                                <?php foreach ($role_codes as $rc): ?>
                                    <option value="<?= esc($rc) ?>"><?= esc(lang('Clergy.standingCommitteeRole.' . $rc)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="scMemberClass" class="form-label"><?= lang('Clergy.standingCommitteeClassLabel') ?> <span class="text-danger">*</span></label>
                            <select class="form-select" id="scMemberClass" name="member_class" required>
                                <?php foreach ($member_classes as $mc): ?>
                                    <option value="<?= esc($mc) ?>"><?= esc(lang('Clergy.standingCommitteeClass.' . $mc)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="scStartedAt" class="form-label"><?= lang('Clergy.standingCommitteeStartedAtLabel') ?> <span class="text-danger">*</span></label>
                            <input type="date" class="form-control" id="scStartedAt" name="started_at" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label for="scEndedAt" class="form-label"><?= lang('Clergy.standingCommitteeEndedAtLabel') ?></label>
                            <input type="date" class="form-control" id="scEndedAt" name="ended_at">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="scElectionRef" class="form-label"><?= lang('Clergy.standingCommitteeElectionRefLabel') ?> <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="scElectionRef" name="election_evidence_reference" maxlength="255" required
                            placeholder="<?= esc(lang('Clergy.standingCommitteeElectionRefPlaceholder')) ?>">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                    <button type="submit" class="btn btn-outline-primary"><?= lang('App.save') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="endCommitteeSeatModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="endCommitteeSeatForm">
                <div class="modal-header">
                    <h5 class="modal-title"><?= lang('Clergy.standingCommitteeEndTerm') ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= esc(lang('App.close')) ?>"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="endSeatPositionId">
                    <p class="mb-3"><strong id="endSeatMemberName"></strong></p>
                    <div class="mb-3">
                        <label for="endSeatDate" class="form-label"><?= lang('Clergy.standingCommitteeEndedAtLabel') ?> <span class="text-danger">*</span></label>
                        <input type="date" class="form-control" id="endSeatDate" name="ended_on" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="mb-3">
                        <label for="endSeatReason" class="form-label"><?= lang('Clergy.transferReasonLabel') ?></label>
                        <input type="text" class="form-control" id="endSeatReason" name="reason" maxlength="255">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                    <button type="submit" class="btn btn-outline-danger"><?= lang('Clergy.standingCommitteeEndTerm') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script {csp-script-nonce}>
(function () {
    const baseUrl = <?= json_encode(rtrim(base_url('diocese/standing-committee'), '/')) ?>;
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    const csrfHeader = document.querySelector('meta[name="csrf-header"]')?.content ?? 'X-CSRF-TOKEN';
    const errFallback = <?= json_encode(lang('Clergy.standingCommitteeAddFailed')) ?>;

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

    let searchTimer = null;
    const searchInput = document.getElementById('scPersonSearch');
    const resultsBox = document.getElementById('scSearchResults');
    const selectedId = document.getElementById('scSelectedUserId');
    const selectedDisplay = document.getElementById('scSelectedUserDisplay');

    searchInput?.addEventListener('input', function () {
        clearTimeout(searchTimer);
        const q = searchInput.value.trim();
        if (q.length < 2) {
            resultsBox.innerHTML = '';
            return;
        }
        searchTimer = setTimeout(function () {
            fetch(baseUrl + '/person-search?q=' + encodeURIComponent(q), {
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            }).then(function (r) { return r.json(); }).then(function (res) {
                resultsBox.innerHTML = '';
                (res.data || []).forEach(function (u) {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'list-group-item list-group-item-action py-1 small';
                    btn.textContent = (u.first_name || '') + ' ' + (u.last_name || '') + ' (' + (u.email || '') + ')';
                    btn.addEventListener('click', function () {
                        selectedId.value = u.user_id;
                        selectedDisplay.textContent = btn.textContent;
                        resultsBox.innerHTML = '';
                    });
                    resultsBox.appendChild(btn);
                });
            });
        }, 250);
    });

    document.getElementById('addCommitteeMemberForm')?.addEventListener('submit', function (e) {
        e.preventDefault();
        postForm(baseUrl + '/store', {
            user_id: selectedId.value,
            role_code: document.getElementById('scRoleCode').value,
            member_class: document.getElementById('scMemberClass').value,
            started_at: document.getElementById('scStartedAt').value,
            ended_at: document.getElementById('scEndedAt').value,
            election_evidence_reference: document.getElementById('scElectionRef').value,
        }).then(notifyResult).catch(function () { notifyResult(null); });
    });

    document.querySelectorAll('.js-open-end-seat').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('endSeatPositionId').value = btn.dataset.positionId;
            document.getElementById('endSeatMemberName').textContent = btn.dataset.memberName || '';
            document.getElementById('endSeatReason').value = '';
            new bootstrap.Modal(document.getElementById('endCommitteeSeatModal')).show();
        });
    });

    document.getElementById('endCommitteeSeatForm')?.addEventListener('submit', function (e) {
        e.preventDefault();
        const id = document.getElementById('endSeatPositionId').value;
        postForm(baseUrl + '/end/' + id, {
            ended_on: document.getElementById('endSeatDate').value,
            reason: document.getElementById('endSeatReason').value,
        }).then(notifyResult).catch(function () { notifyResult(null); });
    });
}());
</script>
<?= $this->endSection() ?>
