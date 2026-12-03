<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>

<?php
$diocese = $diocese ?? [];
$review = $review ?? null;
$candidates = $candidates ?? [];
$reviewItems = $review_items ?? [];
$today = date('Y-m-d');
$dioceseId = (int) ($diocese['id'] ?? 0);
$reviewUrl = base_url('system/diocesan-ordinaries/review/' . $dioceseId);
// A consumed review is history: allow starting a successor review.
$status = $review !== null && ($review['position_id'] ?? null) === null ? ($review['status'] ?? null) : null;
$reviewerOneItems = json_decode((string) ($review['reviewer_one_items'] ?? ''), true);
$reviewerTwoItems = json_decode((string) ($review['reviewer_two_items'] ?? ''), true);
$reviewerOneItems = is_array($reviewerOneItems) ? $reviewerOneItems : [];
$reviewerTwoItems = is_array($reviewerTwoItems) ? $reviewerTwoItems : [];
?>

<div class="d-flex justify-content-start align-items-center mb-3 gap-2">
    <a href="<?= base_url('system/diocesan-ordinaries') ?>" class="btn btn-outline-secondary btn-sm">
        &larr; <?= lang('System.diocesanOrdinaryReviewBack') ?>
    </a>
</div>

<?php if ($status === 'approved'): ?>
    <div class="card mb-4">
        <div class="card-body">
            <div class="d-flex align-items-center gap-2 mb-2">
                <h5 class="mb-0"><?= lang('System.diocesanOrdinaryReviewTitle') ?> #<?= (int) $review['id'] ?></h5>
                <span class="badge border border-success text-success fw-normal">
                    <?= lang('System.ordinaryReviewStatusApproved') ?>
                </span>
            </div>
            <p class="text-muted mb-3">
                <?= lang('System.ordinaryReviewApprovedNotice', ['{id}' => (int) $review['id']]) ?>
            </p>
            <dl class="row mb-0">
                <dt class="col-sm-4"><?= lang('System.diocesanOrdinaryUser') ?></dt>
                <dd class="col-sm-8">
                    <?= esc(trim((string) ($review['candidate_first_name'] ?? '') . ' ' . (string) ($review['candidate_last_name'] ?? '')) ?: lang('System.diocesanOrdinaryUserNumber', [(int) $review['candidate_user_id']])) ?>
                </dd>
                <dt class="col-sm-4"><?= lang('System.diocesanOrdinaryOfficeStartedOn') ?></dt>
                <dd class="col-sm-8"><?= esc((string) $review['office_started_on']) ?></dd>
                <dt class="col-sm-4"><?= lang('System.diocesanOrdinaryOrdainedOn') ?></dt>
                <dd class="col-sm-8"><?= esc($review['ordained_on'] !== null ? (string) $review['ordained_on'] : '—') ?></dd>
                <dt class="col-sm-4"><?= lang('System.ordinaryReviewDocumentsReference') ?></dt>
                <dd class="col-sm-8"><?= esc((string) $review['documents_reference']) ?></dd>
                <dt class="col-sm-4"><?= lang('System.ordinaryReviewReviewers') ?></dt>
                <dd class="col-sm-8">
                    <?= esc((string) $review['reviewer_one_name']) ?> &middot;
                    <?= esc((string) $review['reviewer_two_name']) ?>
                </dd>
            </dl>
            <form action="<?= $reviewUrl ?>/cancel" method="post" class="mt-3">
                <?= csrf_field() ?>
                <input type="hidden" name="review_id" value="<?= (int) $review['id'] ?>">
                <button type="submit" class="btn btn-outline-secondary btn-sm">
                    <?= lang('System.ordinaryReviewCancel') ?>
                </button>
            </form>
        </div>
    </div>
<?php endif; ?>

<?php if ($status === 'pending'): ?>
    <div class="card mb-4">
        <div class="card-body">
            <div class="d-flex align-items-center gap-2 mb-3">
                <h5 class="mb-0"><?= lang('System.diocesanOrdinaryReviewTitle') ?> #<?= (int) $review['id'] ?></h5>
                <span class="badge border border-warning text-warning fw-normal">
                    <?= lang('System.ordinaryReviewStatusPending') ?>
                </span>
            </div>
            <dl class="row mb-0">
                <dt class="col-sm-4"><?= lang('System.diocesanOrdinaryColDiocese') ?></dt>
                <dd class="col-sm-8"><?= esc((string) ($diocese['diocese_name'] ?? '')) ?></dd>
                <dt class="col-sm-4"><?= lang('System.diocesanOrdinaryUser') ?></dt>
                <dd class="col-sm-8">
                    <?= esc(trim((string) ($review['candidate_first_name'] ?? '') . ' ' . (string) ($review['candidate_last_name'] ?? '')) ?: lang('System.diocesanOrdinaryUserNumber', [(int) $review['candidate_user_id']])) ?>
                </dd>
                <dt class="col-sm-4"><?= lang('System.diocesanOrdinaryOfficeStartedOn') ?></dt>
                <dd class="col-sm-8"><?= esc((string) $review['office_started_on']) ?></dd>
                <dt class="col-sm-4"><?= lang('System.diocesanOrdinaryOrdainedOn') ?></dt>
                <dd class="col-sm-8"><?= esc($review['ordained_on'] !== null ? (string) $review['ordained_on'] : '—') ?></dd>
                <dt class="col-sm-4"><?= lang('System.ordinaryReviewDocumentsReference') ?></dt>
                <dd class="col-sm-8"><?= esc((string) $review['documents_reference']) ?></dd>
                <?php if (! empty($review['review_notes'])): ?>
                    <dt class="col-sm-4"><?= lang('System.ordinaryReviewNotes') ?></dt>
                    <dd class="col-sm-8"><?= nl2br(esc((string) $review['review_notes'])) ?></dd>
                <?php endif; ?>
            </dl>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <?php foreach ([1 => 'reviewer_one', 2 => 'reviewer_two'] as $slot => $prefix): ?>
            <?php
            $name = (string) $review[$prefix . '_name'];
            $confirmedAt = $review[$prefix . '_confirmed_at'];
            $confirmedItems = $slot === 1 ? $reviewerOneItems : $reviewerTwoItems;
            ?>
            <div class="col-lg-6">
                <div class="card h-100">
                    <div class="card-body">
                        <h6 class="card-title"><?= esc($name) ?></h6>
                        <?php if ($confirmedAt !== null): ?>
                            <span class="badge border border-success text-success fw-normal mb-2">
                                <?= lang('System.ordinaryReviewStatusConfirmed') ?>
                                <?= esc((string) $confirmedAt) ?>
                            </span>
                            <div class="d-flex flex-wrap gap-1">
                                <?php foreach ($confirmedItems as $item): ?>
                                    <span class="badge border border-secondary text-secondary fw-normal">
                                        <?= esc(lang('System.ordinaryReviewItem_' . $item)) ?>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <p class="text-muted small"><?= lang('System.ordinaryReviewConfirmHint') ?></p>
                            <form action="<?= $reviewUrl ?>/confirm" method="post">
                                <?= csrf_field() ?>
                                <input type="hidden" name="review_id" value="<?= (int) $review['id'] ?>">
                                <input type="hidden" name="slot" value="<?= $slot ?>">
                                <?php foreach ($reviewItems as $item): ?>
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="items[]"
                                            value="<?= esc($item) ?>" id="reviewItem<?= $slot ?>_<?= esc($item) ?>" required>
                                        <label class="form-check-label" for="reviewItem<?= $slot ?>_<?= esc($item) ?>">
                                            <?= esc(lang('System.ordinaryReviewItem_' . $item)) ?>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                                <button type="submit" class="btn btn-outline-primary btn-sm mt-2">
                                    <?= lang('System.ordinaryReviewConfirm') ?>
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="row g-3">
        <div class="col-lg-6">
            <div class="card">
                <div class="card-body">
                    <h6 class="card-title"><?= lang('System.ordinaryReviewReject') ?></h6>
                    <form action="<?= $reviewUrl ?>/reject" method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="review_id" value="<?= (int) $review['id'] ?>">
                        <div class="mb-2">
                            <label for="rejectReason<?= $dioceseId ?>" class="form-label">
                                <?= lang('System.ordinaryReviewRejectReason') ?>
                            </label>
                            <textarea name="reason" id="rejectReason<?= $dioceseId ?>" class="form-control"
                                maxlength="500" required></textarea>
                        </div>
                        <button type="submit" class="btn btn-outline-danger btn-sm">
                            <?= lang('System.ordinaryReviewReject') ?>
                        </button>
                    </form>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card">
                <div class="card-body">
                    <h6 class="card-title"><?= lang('System.ordinaryReviewCancel') ?></h6>
                    <p class="text-muted small"><?= lang('System.ordinaryReviewCancelHint') ?></p>
                    <form action="<?= $reviewUrl ?>/cancel" method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="review_id" value="<?= (int) $review['id'] ?>">
                        <button type="submit" class="btn btn-outline-secondary btn-sm">
                            <?= lang('System.ordinaryReviewCancel') ?>
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php if ($status === null || in_array($status, ['rejected', 'cancelled'], true)): ?>
    <?php if ($status !== null): ?>
        <div class="alert alert-warning" role="alert">
            <?= lang('System.ordinaryReviewStatus_' . $status) ?>
            <?php if (! empty($review['review_notes'])): ?>
                <div class="small mt-1"><?= nl2br(esc((string) $review['review_notes'])) ?></div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-body">
            <h5 class="card-title mb-3"><?= lang('System.ordinaryReviewCreateTitle') ?></h5>
            <p class="text-muted">
                <?= lang('System.ordinaryReviewCreateHint') ?>
            </p>
            <?php if ($candidates === []): ?>
                <div class="alert alert-info" role="alert">
                    <?= lang('System.diocesanOrdinaryAccountHint') ?>
                </div>
            <?php else: ?>
                <form action="<?= $reviewUrl ?>/store" method="post">
                    <?= csrf_field() ?>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="candidateUser<?= $dioceseId ?>" class="form-label">
                                <?= lang('System.diocesanOrdinaryUser') ?>
                            </label>
                            <select name="candidate_user_id" id="candidateUser<?= $dioceseId ?>" class="form-select" required>
                                <option value=""><?= lang('System.diocesanOrdinarySelectUser') ?></option>
                                <?php foreach ($candidates as $candidate): ?>
                                    <?php $candidateName = trim((string) ($candidate['first_name'] ?? '') . ' ' . (string) ($candidate['last_name'] ?? '')); ?>
                                    <option value="<?= (int) $candidate['user_id'] ?>"
                                        <?= (string) old('candidate_user_id', '') === (string) $candidate['user_id'] ? 'selected' : '' ?>>
                                        <?= esc($candidateName !== '' ? $candidateName : lang('System.diocesanOrdinaryUserNumber', [(int) $candidate['user_id']])) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label for="officeStartedOn<?= $dioceseId ?>" class="form-label">
                                <?= lang('System.diocesanOrdinaryOfficeStartedOn') ?>
                            </label>
                            <input type="date" name="office_started_on" id="officeStartedOn<?= $dioceseId ?>"
                                class="form-control"
                                value="<?= esc((string) old('office_started_on', $today)) ?>"
                                max="<?= esc($today) ?>" required>
                        </div>
                        <div class="col-md-3">
                            <label for="ordainedOn<?= $dioceseId ?>" class="form-label">
                                <?= lang('System.diocesanOrdinaryOrdainedOn') ?>
                            </label>
                            <input type="date" name="ordained_on" id="ordainedOn<?= $dioceseId ?>" class="form-control"
                                value="<?= esc((string) old('ordained_on', '')) ?>">
                        </div>
                        <div class="col-12">
                            <label for="documentsReference<?= $dioceseId ?>" class="form-label">
                                <?= lang('System.ordinaryReviewDocumentsReference') ?>
                            </label>
                            <input type="text" name="documents_reference" id="documentsReference<?= $dioceseId ?>"
                                class="form-control" maxlength="255"
                                value="<?= esc((string) old('documents_reference', '')) ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label for="reviewerOne<?= $dioceseId ?>" class="form-label">
                                <?= lang('System.ordinaryReviewReviewerOne') ?>
                            </label>
                            <input type="text" name="reviewer_one_name" id="reviewerOne<?= $dioceseId ?>"
                                class="form-control" maxlength="191"
                                value="<?= esc((string) old('reviewer_one_name', '')) ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label for="reviewerTwo<?= $dioceseId ?>" class="form-label">
                                <?= lang('System.ordinaryReviewReviewerTwo') ?>
                            </label>
                            <input type="text" name="reviewer_two_name" id="reviewerTwo<?= $dioceseId ?>"
                                class="form-control" maxlength="191"
                                value="<?= esc((string) old('reviewer_two_name', '')) ?>" required>
                        </div>
                        <div class="col-12">
                            <label for="reviewNotes<?= $dioceseId ?>" class="form-label">
                                <?= lang('System.ordinaryReviewNotes') ?>
                            </label>
                            <textarea name="review_notes" id="reviewNotes<?= $dioceseId ?>" class="form-control"
                                maxlength="2000"><?= esc((string) old('review_notes', '')) ?></textarea>
                        </div>
                    </div>
                    <div class="mt-3">
                        <button type="submit" class="btn btn-outline-primary">
                            <?= lang('System.ordinaryReviewCreateSubmit') ?>
                        </button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?= $this->endSection() ?>
