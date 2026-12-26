<?= $this->extend('Diocese\Views\layouts/main') ?>

<?= $this->section('content') ?>

<?php
$parishId = (int) ($parish['id'] ?? 0);
$isAvailable = (bool) ($bootstrapAvailable ?? false);
$rows = is_array($affiliations ?? null) ? $affiliations : [];
$options = is_array($statusOptions ?? null) ? $statusOptions : [];
$pendingReviewCount = (int) ($pendingReviewCount ?? 0);
$pendingProfileCount = (int) ($pendingProfileCount ?? 0);
$canManageParishAdmins = (bool) ($canManageParishAdmins ?? false);
$canManageClergy = (bool) ($canManageClergy ?? false);
?>

<div class="d-flex justify-content-start align-items-center mb-3">
    <a href="<?= base_url('parish_list') ?>" class="btn btn-outline-secondary me-2">
        <i class="bi bi-arrow-left" aria-hidden="true"></i> <?= lang('Diocesan.btn_back') ?>
    </a>
</div>

<div class="alert alert-info" role="status">
    <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
    <?= esc(lang('Diocesan.membershipBootstrapHelp')) ?>
</div>

<?php if (! $isAvailable): ?>
    <div class="alert alert-warning" role="alert">
        <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
        <?= esc(lang('Diocesan.membershipBootstrapUnavailable')) ?>
    </div>
<?php else: ?>
    <?php if ($pendingReviewCount > 0 || $pendingProfileCount > 0): ?>
        <div class="alert alert-warning" role="status">
            <i class="bi bi-hourglass-split me-1" aria-hidden="true"></i>
            <?php if ($pendingProfileCount > 0): ?>
                <?= esc(lang('Diocesan.membershipBootstrapPendingWithIncompleteNotice', [$pendingReviewCount, $pendingProfileCount])) ?>
            <?php else: ?>
                <?= esc(lang('Diocesan.membershipBootstrapPendingNotice', [$pendingReviewCount])) ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="card mb-4">
        <div class="card-header">
            <h5 class="mb-0"><?= esc((string) ($parish['name'] ?? '')) ?></h5>
            <small class="text-muted"><?= esc(lang('Diocesan.membershipBootstrapTitle')) ?></small>
        </div>
        <div class="card-body p-0">
            <?php if ($rows === []): ?>
                <div class="p-4">
                    <p class="text-muted mb-2">
                        <?= esc(($pendingReviewCount > 0 || $pendingProfileCount > 0)
                            ? lang('Diocesan.membershipBootstrapNoApprovedAffiliations')
                            : lang('Diocesan.membershipBootstrapNoAffiliations')) ?>
                    </p>
                    <?php if ($canManageParishAdmins || $canManageClergy): ?>
                        <div class="d-flex flex-wrap gap-2 mt-3">
                            <?php if ($canManageParishAdmins): ?>
                                <a href="<?= base_url('diocese/parish-admins?parish_id=' . $parishId) ?>" class="btn btn-sm btn-outline-primary">
                                    <i class="bi bi-person-plus me-1" aria-hidden="true"></i><?= esc(lang('Diocesan.membershipBootstrapInviteParishAdmin')) ?>
                                </a>
                            <?php endif; ?>
                            <?php if ($canManageClergy): ?>
                                <a href="<?= base_url('diocese/clergy/create') ?>" class="btn btn-sm btn-outline-secondary">
                                    <i class="bi bi-person-badge me-1" aria-hidden="true"></i><?= esc(lang('Diocesan.membershipBootstrapInviteClergy')) ?>
                                </a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php if (! $canManageParishAdmins): ?>
                        <p class="small text-muted mt-2 mb-0"><?= esc(lang('Diocesan.membershipBootstrapPrimaryAdminNote')) ?></p>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col"><?= lang('App.colName') ?></th>
                                <th scope="col"><?= lang('App.colStatus') ?></th>
                                <th scope="col"><?= lang('Diocesan.membershipBootstrapPortalAccount') ?></th>
                                <th scope="col"><?= lang('App.colActions') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $row): ?>
                                <?php
                                $personId = (int) ($row['person_id'] ?? 0);
                                $name = trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? ''));
                                if ($name === '') {
                                    $name = lang('Diocesan.membershipBootstrapPersonFallback', [$personId > 0 ? $personId : (int) ($row['id'] ?? 0)]);
                                }
                                $status = (string) ($row['membership_status'] ?? 'visitor');
                                $statusLabel = \App\Services\MembershipStatusService::label($status);
                                $badgeColor = \App\Services\MembershipStatusService::badgeColor($status);
                                $hasPortalAccount = (int) ($row['linked_user_id'] ?? 0) > 0;
                                $updateUrl = base_url('diocese/parishes/' . $parishId . '/affiliations/' . (int) ($row['id'] ?? 0) . '/status');
                                ?>
                                <tr>
                                    <td><strong><?= esc($name) ?></strong></td>
                                    <td>
                                        <span class="badge border border-<?= esc($badgeColor, 'attr') ?> text-<?= esc($badgeColor, 'attr') ?> fw-normal">
                                            <?= esc($statusLabel) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php $portalBadgeColor = $hasPortalAccount ? 'success' : 'secondary'; ?>
                                        <span class="badge border border-<?= $portalBadgeColor ?> text-<?= $portalBadgeColor ?> fw-normal">
                                            <?= $hasPortalAccount ? lang('App.yes') : lang('App.no') ?>
                                        </span>
                                    </td>
                                    <td>
                                        <button type="button"
                                            class="btn btn-sm btn-outline-primary js-affiliation-status"
                                            data-bs-toggle="modal"
                                            data-bs-target="#affiliationStatusModal"
                                            data-update-url="<?= esc($updateUrl, 'attr') ?>"
                                            data-person-name="<?= esc($name, 'attr') ?>"
                                            data-current-status="<?= esc($status, 'attr') ?>"
                                            data-current-label="<?= esc($statusLabel, 'attr') ?>">
                                            <i class="bi bi-arrow-repeat" aria-hidden="true"></i> <?= lang('Diocesan.membershipBootstrapChangeStatus') ?>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?= $this->endSection() ?>

<?= $this->section('modals') ?>
<div class="modal fade" id="affiliationStatusModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="affiliationStatusForm">
                <div class="modal-header">
                    <h5 class="modal-title"><?= lang('Diocesan.membershipBootstrapChangeStatus') ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= esc(lang('App.close')) ?>"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-3">
                        <strong id="affiliationStatusPerson"></strong><br>
                        <span class="text-muted"><?= lang('Diocesan.membershipBootstrapCurrentStatus') ?>:</span>
                        <span id="affiliationStatusCurrent"></span>
                    </p>
                    <div class="mb-3">
                        <label for="affiliationStatusTarget" class="form-label"><?= lang('Diocesan.membershipBootstrapTargetStatus') ?></label>
                        <select id="affiliationStatusTarget" class="form-select" required>
                            <?php foreach ($options as $option): ?>
                                <option value="<?= esc((string) ($option['value'] ?? ''), 'attr') ?>">
                                    <?= esc((string) ($option['label'] ?? '')) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-0">
                        <label for="affiliationStatusReason" class="form-label"><?= lang('Diocesan.membershipBootstrapReason') ?></label>
                        <textarea id="affiliationStatusReason" class="form-control" rows="3" maxlength="500"></textarea>
                        <div class="form-text"><?= esc(lang('Diocesan.membershipBootstrapReasonHelp')) ?></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                    <button type="submit" class="btn btn-outline-primary" id="affiliationStatusSubmit"><?= lang('App.save') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script {csp-script-nonce}>
document.addEventListener('DOMContentLoaded', function () {
    const modalEl = document.getElementById('affiliationStatusModal');
    const form = document.getElementById('affiliationStatusForm');
    if (!modalEl || !form) {
        return;
    }

    const personEl = document.getElementById('affiliationStatusPerson');
    const currentEl = document.getElementById('affiliationStatusCurrent');
    const targetEl = document.getElementById('affiliationStatusTarget');
    const reasonEl = document.getElementById('affiliationStatusReason');
    const submitEl = document.getElementById('affiliationStatusSubmit');
    const terminalStatuses = <?= json_encode(array_values($terminalStatuses ?? [])) ?>;
    let updateUrl = '';
    let currentStatus = '';

    function notify(message, type) {
        if (typeof showAppToast === 'function') {
            showAppToast(message, type);
        } else {
            window.alert(message);
        }
    }

    function updateReasonRequirement() {
        const statusChanging = targetEl.value !== currentStatus;
        reasonEl.required = statusChanging
            && (terminalStatuses.includes(targetEl.value) || terminalStatuses.includes(currentStatus));
    }

    modalEl.addEventListener('show.bs.modal', function (event) {
        const trigger = event.relatedTarget;
        if (!trigger) {
            return;
        }

        updateUrl = trigger.getAttribute('data-update-url') || '';
        currentStatus = trigger.getAttribute('data-current-status') || '';
        personEl.textContent = trigger.getAttribute('data-person-name') || '';
        currentEl.textContent = trigger.getAttribute('data-current-label') || currentStatus;
        targetEl.value = currentStatus;
        reasonEl.value = '';
        updateReasonRequirement();
    });

    targetEl.addEventListener('change', updateReasonRequirement);

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (updateUrl === '') {
            return;
        }
        if (!form.checkValidity()) {
            form.reportValidity();
            return;
        }

        submitEl.disabled = true;
        window.CsrfFetch.post(updateUrl, {
            membership_status: targetEl.value,
            reason: reasonEl.value
        }).then(function (payload) {
            const message = payload && payload.message ? payload.message : <?= json_encode(lang('Diocesan.membershipBootstrapUpdateFailed')) ?>;
            if (payload && payload.success) {
                notify(message, 'success');
                bootstrap.Modal.getOrCreateInstance(modalEl).hide();
                window.setTimeout(function () {
                    window.location.reload();
                }, 500);
                return;
            }

            let details = [];
            if (payload && payload.errors && typeof payload.errors === 'object') {
                details = Object.values(payload.errors).map(String);
            }
            notify(details.length > 0 ? message + ' ' + details.join(' ') : message, 'danger');
        }).finally(function () {
            submitEl.disabled = false;
        });
    });
});
</script>
<?= $this->endSection() ?>
