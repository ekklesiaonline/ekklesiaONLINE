<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>

<?php
$dioceses = $dioceses ?? [];
$ordinaryByDiocese = $ordinary_by_diocese ?? [];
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
                            $candidates = $candidatesByDiocese[$dioceseId] ?? [];
                            $review = $reviewsByDiocese[$dioceseId] ?? null;
                            // A consumed review (linked to a position) is history, not install readiness.
                            $reviewStatus = $review !== null && ($review['position_id'] ?? null) === null
                                ? ($review['status'] ?? null) : null;
                            $ordinaryEffective = $ordinary !== null && (bool) ($ordinary['effective'] ?? false);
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
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($ordinary !== null): ?>
                                        <?= esc((string) $ordinary['started_at']) ?>
                                    <?php else: ?>
                                        <span class="text-muted">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($ordinary !== null): ?>
                                        <button type="button" class="btn btn-outline-danger btn-sm"
                                            data-bs-toggle="modal" data-bs-target="#endOfficeModal<?= $dioceseId ?>">
                                            <?= lang('System.diocesanOrdinaryEndOffice') ?>
                                        </button>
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
                            <?= lang('System.diocesanOrdinaryReviewApprovedNotice', ['{id}' => (int) $review['id']]) ?>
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
    $endModalId = 'endOfficeModal' . $dioceseId;
    $restoreEndModal = $openModal === $endModalId;
    ?>
    <div class="modal fade" id="<?= esc($endModalId) ?>" tabindex="-1"
        aria-labelledby="<?= esc($endModalId) ?>Label" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="<?= base_url('system/diocesan-ordinaries/end/' . (int) $ordinary['position_id']) ?>" method="post">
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
                        <div class="mb-3">
                            <label for="ordinaryEndedOn<?= $dioceseId ?>" class="form-label">
                                <?= lang('System.diocesanOrdinaryEndOn') ?>
                            </label>
                            <input type="date" name="ended_on" id="ordinaryEndedOn<?= $dioceseId ?>"
                                class="form-control"
                                value="<?= esc((string) ($restoreEndModal ? old('ended_on', $today) : $today)) ?>"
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
