<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>

<?php
$dioceses = $dioceses ?? [];
$ordinaryByDiocese = $ordinary_by_diocese ?? [];
$successionByDiocese = $succession_by_diocese ?? [];
$candidatesByDiocese = $candidates_by_diocese ?? [];
$reviewsByDiocese = $reviews_by_diocese ?? [];
$today = date('Y-m-d');
$openModal = (string) session('open_modal');
?>

<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col"><?= lang('System.diocesanOrdinaryColDiocese') ?></th>
                        <th scope="col"><?= lang('System.diocesanOrdinaryColProvince') ?></th>
                        <th scope="col"><?= lang('System.diocesanOrdinaryColOrdinary') ?></th>
                        <th scope="col"><?= lang('System.diocesanOrdinaryColSince') ?></th>
                        <th scope="col"><?= lang('System.diocesanOrdinaryColActions') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($dioceses === []): ?>
                        <tr>
                            <td colspan="5" class="text-center text-muted py-3"><?= lang('System.diocesanOrdinariesEmpty') ?></td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($dioceses as $diocese): ?>
                            <?php
                            $dioceseId = (int) $diocese['id'];
                            $ordinary = $ordinaryByDiocese[$dioceseId] ?? null;
                            $succession = $successionByDiocese[$dioceseId] ?? null;
                            $outgoingOrdinary = $succession['ordinary'] ?? null;
                            $successor = $succession['coadjutor'] ?? null;
                            $canExecuteSuccession = (bool) ($succession['eligible'] ?? false);
                            $closureOrdinary = $ordinary ?? $outgoingOrdinary;
                            $candidates = $candidatesByDiocese[$dioceseId] ?? [];
                            $review = $reviewsByDiocese[$dioceseId] ?? null;
                            // A consumed review (linked to a position) is history, not install readiness.
                            $reviewStatus = $review !== null && ($review['position_id'] ?? null) === null
                                ? ($review['status'] ?? null) : null;
                            $ordinaryEffective = $ordinary !== null && (bool) ($ordinary['effective'] ?? false);
                            $retirementPassed = $ordinary !== null && ! empty($ordinary['ended_at'])
                                && (string) $ordinary['ended_at'] < $today;
                            ?>
                            <tr>
                                <td><?= esc((string) $diocese['diocese_name']) ?></td>
                                <td><?= esc((string) ($diocese['province_name'] ?? '')) ?></td>
                                <td>
                                    <?php if ($ordinary !== null): ?>
                                        <?= esc(trim((string) ($ordinary['first_name'] ?? '') . ' ' . (string) ($ordinary['last_name'] ?? ''))) ?>
                                        <?php if ($ordinaryEffective): ?>
                                            <span class="badge border border-success text-success fw-normal ms-1">
                                                <?= lang('System.diocesanOrdinaryInstalledBadge') ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="badge border border-danger text-danger fw-normal ms-1">
                                                <?= lang('System.diocesanOrdinaryNotEffective') ?>
                                            </span>
                                            <div class="small text-muted">
                                                <?= lang('System.diocesanOrdinaryNotEffectiveHint') ?>
                                            </div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge border border-warning text-warning fw-normal">
                                            <?= lang('System.diocesanOrdinaryVacant') ?>
                                        </span>
                                        <?php if ($outgoingOrdinary !== null): ?>
                                            <div class="small text-muted">
                                                <?= lang('System.diocesanOrdinaryOutgoing', [
                                                    'name' => esc(trim((string) ($outgoingOrdinary['first_name'] ?? '') . ' ' . (string) ($outgoingOrdinary['last_name'] ?? ''))),
                                                ]) ?>
                                            </div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php if ($successor !== null): ?>
                                        <div class="small text-muted mt-1">
                                            <?= lang('System.diocesanOrdinaryCoadjutor', [
                                                'name' => esc(trim((string) ($successor['first_name'] ?? '') . ' ' . (string) ($successor['last_name'] ?? ''))),
                                            ]) ?>
                                            <span class="badge border border-info text-info fw-normal">
                                                <?= lang('System.diocesanOrdinaryRightOfSuccession') ?>
                                            </span>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($ordinary !== null): ?>
                                        <?= esc((string) $ordinary['started_at']) ?>
                                        <?php if (! empty($ordinary['ended_at'])): ?>
                                            <div class="small text-muted">
                                                <?= lang('System.diocesanOrdinaryRetirementOn') ?>: <?= esc((string) $ordinary['ended_at']) ?>
                                            </div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-muted">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($closureOrdinary !== null): ?>
                                        <div class="dropdown">
                                            <button type="button" class="btn btn-outline-secondary btn-sm dropdown-toggle"
                                                data-bs-toggle="dropdown" aria-expanded="false"
                                                title="<?= esc(lang('System.diocesanOrdinaryColActions'), 'attr') ?>">
                                                <i class="bi bi-three-dots-vertical" aria-hidden="true"></i>
                                            </button>
                                            <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                                <?php if ($ordinary !== null && ! $retirementPassed): ?>
                                                    <li>
                                                        <button type="button" class="dropdown-item"
                                                            data-bs-toggle="modal" data-bs-target="#retirementModal<?= $dioceseId ?>">
                                                            <?= lang('System.diocesanOrdinaryScheduleRetirement') ?>
                                                        </button>
                                                    </li>
                                                <?php endif; ?>
                                                <?php if ($canExecuteSuccession): ?>
                                                    <li>
                                                        <button type="button" class="dropdown-item"
                                                            data-bs-toggle="modal" data-bs-target="#successionModal<?= $dioceseId ?>">
                                                            <?= lang('System.diocesanOrdinarySuccession') ?>
                                                        </button>
                                                    </li>
                                                <?php endif; ?>
                                                <?php if (($ordinary !== null && ! $retirementPassed) || $canExecuteSuccession): ?>
                                                    <li><hr class="dropdown-divider"></li>
                                                <?php endif; ?>
                                                <li>
                                                    <button type="button" class="dropdown-item text-danger"
                                                        data-bs-toggle="modal" data-bs-target="#endOfficeModal<?= $dioceseId ?>">
                                                        <?= lang('System.diocesanOrdinaryEndOffice') ?>
                                                    </button>
                                                </li>
                                            </ul>
                                        </div>
                                    <?php elseif ($reviewStatus === 'approved'): ?>
                                        <button type="button" class="btn btn-outline-primary btn-sm"
                                            data-bs-toggle="modal" data-bs-target="#installOrdinaryModal<?= $dioceseId ?>">
                                            <?= lang('System.installOrdinary') ?>
                                        </button>
                                    <?php elseif ($reviewStatus === 'pending'): ?>
                                        <a href="<?= base_url('system/diocesan-ordinaries/review/' . $dioceseId) ?>"
                                            class="btn btn-outline-warning btn-sm">
                                            <?= lang('System.diocesanOrdinaryReviewInProgress') ?>
                                        </a>
                                    <?php elseif ($candidates === []): ?>
                                        <button type="button" class="btn btn-outline-primary btn-sm" disabled>
                                            <?= lang('System.installOrdinary') ?>
                                        </button>
                                        <div class="form-text"><?= lang('System.diocesanOrdinaryAccountHint') ?></div>
                                    <?php else: ?>
                                        <a href="<?= base_url('system/diocesan-ordinaries/review/' . $dioceseId) ?>"
                                            class="btn btn-outline-primary btn-sm">
                                            <?= lang('System.diocesanOrdinaryStartReview') ?>
                                        </a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('modals') ?>

<?php foreach ($dioceses as $diocese): ?>
    <?php
    $dioceseId = (int) $diocese['id'];
    $ordinary = $ordinaryByDiocese[$dioceseId] ?? null;
    $review = $reviewsByDiocese[$dioceseId] ?? null;
    if ($ordinary !== null || $review === null || ($review['status'] ?? '') !== 'approved'
        || ($review['position_id'] ?? null) !== null) {
        continue;
    }
    $candidateName = trim((string) ($review['candidate_first_name'] ?? '') . ' ' . (string) ($review['candidate_last_name'] ?? ''));
    ?>
    <div class="modal fade" id="installOrdinaryModal<?= $dioceseId ?>" tabindex="-1"
        aria-labelledby="installOrdinaryModalLabel<?= $dioceseId ?>" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="<?= base_url('system/diocesan-ordinaries/install/' . $dioceseId) ?>" method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="review_id" value="<?= (int) $review['id'] ?>">
                    <div class="modal-header">
                        <h5 class="modal-title" id="installOrdinaryModalLabel<?= $dioceseId ?>">
                            <?= lang('System.installDiocesanOrdinary') ?> &ndash; <?= esc((string) $diocese['diocese_name']) ?>
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="alert alert-info" role="alert">
                            <?= lang('System.diocesanOrdinaryReviewApprovedNotice', ['id' => (int) $review['id']]) ?>
                        </div>
                        <dl class="row mb-0">
                            <dt class="col-sm-5"><?= lang('System.diocesanOrdinaryUser') ?></dt>
                            <dd class="col-sm-7">
                                <?= esc($candidateName !== '' ? $candidateName : lang('System.diocesanOrdinaryUserNumber', [(int) $review['candidate_user_id']])) ?>
                            </dd>
                            <dt class="col-sm-5"><?= lang('System.diocesanOrdinaryOfficeStartedOn') ?></dt>
                            <dd class="col-sm-7"><?= esc((string) $review['office_started_on']) ?></dd>
                            <dt class="col-sm-5"><?= lang('System.diocesanOrdinaryOrdainedOn') ?></dt>
                            <dd class="col-sm-7"><?= esc($review['ordained_on'] !== null ? (string) $review['ordained_on'] : '—') ?></dd>
                            <dt class="col-sm-5"><?= lang('System.ordinaryReviewDocumentsReference') ?></dt>
                            <dd class="col-sm-7"><?= esc((string) $review['documents_reference']) ?></dd>
                            <dt class="col-sm-5"><?= lang('System.ordinaryReviewReviewers') ?></dt>
                            <dd class="col-sm-7">
                                <?= esc(trim((string) $review['reviewer_one_name'] . ' & ' . (string) $review['reviewer_two_name'])) ?>
                            </dd>
                        </dl>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                            <?= lang('App.cancel') ?>
                        </button>
                        <button type="submit" class="btn btn-outline-primary">
                            <?= lang('System.installOrdinary') ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endforeach; ?>

<?php foreach ($dioceses as $diocese): ?>
    <?php
    $dioceseId = (int) $diocese['id'];
    $ordinary = $ordinaryByDiocese[$dioceseId] ?? null;
    if ($ordinary === null) {
        continue;
    }
    $retirementModalId = 'retirementModal' . $dioceseId;
    $restoreRetirementModal = $openModal === $retirementModalId;
    ?>
    <div class="modal fade" id="<?= esc($retirementModalId) ?>" tabindex="-1"
        aria-labelledby="<?= esc($retirementModalId) ?>Label" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="<?= base_url('system/diocesan-ordinaries/retirement/' . (int) $ordinary['position_id']) ?>" method="post">
                    <?= csrf_field() ?>
                    <div class="modal-header">
                        <h5 class="modal-title" id="<?= esc($retirementModalId) ?>Label">
                            <?= lang('System.diocesanOrdinaryRetirementTitle') ?> &ndash; <?= esc((string) $diocese['diocese_name']) ?>
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="alert alert-info" role="alert">
                            <?= lang('System.diocesanOrdinaryRetirementWarning') ?>
                        </div>
                        <div class="mb-3">
                            <label for="ordinaryRetirementOn<?= $dioceseId ?>" class="form-label">
                                <?= lang('System.diocesanOrdinaryRetirementOn') ?>
                            </label>
                            <input type="date" name="retirement_on" id="ordinaryRetirementOn<?= $dioceseId ?>"
                                class="form-control"
                                value="<?= esc((string) ($restoreRetirementModal ? old('retirement_on', (string) ($ordinary['ended_at'] ?? '')) : (string) ($ordinary['ended_at'] ?? ''))) ?>"
                                min="<?= esc($today) ?>" required>
                        </div>
                        <div class="mb-3">
                            <label for="ordinaryRetirementEvidence<?= $dioceseId ?>" class="form-label">
                                <?= lang('System.diocesanOrdinaryEvidenceReference') ?>
                            </label>
                            <input type="text" name="evidence_reference" id="ordinaryRetirementEvidence<?= $dioceseId ?>"
                                class="form-control" maxlength="255" required
                                value="<?= esc((string) ($restoreRetirementModal ? old('evidence_reference', '') : '')) ?>">
                            <div class="form-text"><?= lang('System.diocesanOrdinaryRetirementEvidenceHint') ?></div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                            <?= lang('App.cancel') ?>
                        </button>
                        <button type="submit" class="btn btn-outline-primary">
                            <?= lang('System.diocesanOrdinaryScheduleRetirement') ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endforeach; ?>

<?php foreach ($dioceses as $diocese): ?>
    <?php
    $dioceseId = (int) $diocese['id'];
    $ordinary = $ordinaryByDiocese[$dioceseId] ?? null;
    $succession = $successionByDiocese[$dioceseId] ?? null;
    $officeToClose = $ordinary ?? ($succession['ordinary'] ?? null);
    $successor = $succession['coadjutor'] ?? null;
    if ($officeToClose === null) {
        continue;
    }
    $endModalId = 'endOfficeModal' . $dioceseId;
    $restoreEndModal = $openModal === $endModalId;
    $defaultEndedOn = (string) ($succession['default_ended_on'] ?? $today);
    ?>
    <div class="modal fade" id="<?= esc($endModalId) ?>" tabindex="-1"
        aria-labelledby="<?= esc($endModalId) ?>Label" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="<?= base_url('system/diocesan-ordinaries/end/' . (int) $officeToClose['position_id']) ?>" method="post">
                    <?= csrf_field() ?>
                    <div class="modal-header">
                        <h5 class="modal-title" id="<?= esc($endModalId) ?>Label">
                            <?= lang('System.diocesanOrdinaryEndOfficeTitle') ?> &ndash; <?= esc((string) $diocese['diocese_name']) ?>
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="alert alert-warning" role="alert">
                            <?= lang('System.diocesanOrdinaryEndOfficeWarning') ?>
                        </div>
                        <?php if ($successor !== null): ?>
                            <div class="alert alert-info" role="alert">
                                <?= lang('System.diocesanOrdinaryEndOfficeSuccessionHint') ?>
                            </div>
                        <?php endif; ?>
                        <div class="mb-3">
                            <label for="ordinaryEndedOn<?= $dioceseId ?>" class="form-label">
                                <?= lang('System.diocesanOrdinaryEndOn') ?>
                            </label>
                            <input type="date" name="ended_on" id="ordinaryEndedOn<?= $dioceseId ?>"
                                class="form-control"
                                value="<?= esc((string) ($restoreEndModal ? old('ended_on', $defaultEndedOn) : $defaultEndedOn)) ?>"
                                max="<?= esc($today) ?>" required>
                        </div>
                        <div class="mb-3">
                            <label for="ordinaryEndReason<?= $dioceseId ?>" class="form-label">
                                <?= lang('System.diocesanOrdinaryEndReason') ?>
                            </label>
                            <textarea name="reason" id="ordinaryEndReason<?= $dioceseId ?>" class="form-control"
                                maxlength="255" required><?= esc((string) ($restoreEndModal ? old('reason', '') : '')) ?></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                            <?= lang('App.cancel') ?>
                        </button>
                        <button type="submit" class="btn btn-outline-danger">
                            <?= lang('System.diocesanOrdinaryEndOffice') ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endforeach; ?>

<?php foreach ($dioceses as $diocese): ?>
    <?php
    $dioceseId = (int) $diocese['id'];
    $succession = $successionByDiocese[$dioceseId] ?? null;
    if (! (bool) ($succession['eligible'] ?? false)) {
        continue;
    }
    $ordinary = $succession['ordinary'];
    $successor = $succession['coadjutor'];
    $successionModalId = 'successionModal' . $dioceseId;
    $restoreSuccessionModal = $openModal === $successionModalId;
    $defaultEndedOn = (string) $succession['default_ended_on'];
    $ordinaryName = trim((string) ($ordinary['first_name'] ?? '') . ' ' . (string) ($ordinary['last_name'] ?? ''));
    $successorName = trim((string) ($successor['first_name'] ?? '') . ' ' . (string) ($successor['last_name'] ?? ''));
    ?>
    <div class="modal fade" id="<?= esc($successionModalId) ?>" tabindex="-1"
        aria-labelledby="<?= esc($successionModalId) ?>Label" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="<?= base_url('system/diocesan-ordinaries/succession/' . $dioceseId) ?>" method="post">
                    <?= csrf_field() ?>
                    <div class="modal-header">
                        <h5 class="modal-title" id="<?= esc($successionModalId) ?>Label">
                            <?= lang('System.diocesanOrdinarySuccessionTitle') ?> &ndash; <?= esc((string) $diocese['diocese_name']) ?>
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="alert alert-warning" role="alert">
                            <?= lang('System.diocesanOrdinarySuccessionWarning', [
                                'ordinary' => esc($ordinaryName !== '' ? $ordinaryName : lang('System.diocesanOrdinaryUserNumber', [(int) $ordinary['user_id']])),
                                'successor' => esc($successorName !== '' ? $successorName : lang('System.diocesanOrdinaryUserNumber', [(int) $successor['user_id']])),
                            ]) ?>
                        </div>
                        <div class="mb-3">
                            <label for="successionEndedOn<?= $dioceseId ?>" class="form-label">
                                <?= lang('System.diocesanOrdinaryEndOn') ?>
                            </label>
                            <input type="date" name="ended_on" id="successionEndedOn<?= $dioceseId ?>"
                                class="form-control"
                                value="<?= esc((string) ($restoreSuccessionModal ? old('ended_on', $defaultEndedOn) : $defaultEndedOn)) ?>"
                                max="<?= esc($today) ?>" required>
                        </div>
                        <div class="mb-3">
                            <label for="successionEvidence<?= $dioceseId ?>" class="form-label">
                                <?= lang('System.diocesanOrdinaryEvidenceReference') ?>
                            </label>
                            <input type="text" name="evidence_reference" id="successionEvidence<?= $dioceseId ?>"
                                class="form-control" maxlength="255" required
                                value="<?= esc((string) ($restoreSuccessionModal ? old('evidence_reference', '') : '')) ?>">
                            <div class="form-text"><?= lang('System.diocesanOrdinarySuccessionEvidenceHint') ?></div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                            <?= lang('App.cancel') ?>
                        </button>
                        <button type="submit" class="btn btn-outline-primary">
                            <?= lang('System.diocesanOrdinarySuccession') ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endforeach; ?>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script {csp-script-nonce}>
document.addEventListener('DOMContentLoaded', function () {
    const modalId = <?= json_encode($openModal) ?>;
    if (!modalId) {
        return;
    }
    const modalElement = document.getElementById(modalId);
    if (modalElement) {
        bootstrap.Modal.getOrCreateInstance(modalElement).show();
    }
});
</script>
<?= $this->endSection() ?>
