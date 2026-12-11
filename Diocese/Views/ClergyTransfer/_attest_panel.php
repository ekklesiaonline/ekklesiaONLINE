<?php
/**
 * Standing Committee collegial attestation modal (Constitution Art. IV / Canon III.5.2.a).
 * Required variables: none (populated dynamically via data-* attributes).
 */
?>
<div class="modal fade" id="attestTransferModal" tabindex="-1" aria-labelledby="attestTransferModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <form id="attestTransferForm">
                <div class="modal-header">
                    <h5 class="modal-title" id="attestTransferModalLabel">
                        <i class="bi bi-people me-1" aria-hidden="true"></i><?= lang('Clergy.transferAttestModalTitle') ?>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= esc(lang('App.close')) ?>"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="transfer_id" id="attestTransferId" value="">
                    <input type="hidden" name="action" id="attestAction" value="">

                    <p class="mb-2">
                        <strong><?= lang('Clergy.transferClericLabel') ?>:</strong> <span id="attestClericName"></span>
                        <span class="badge border border-info text-info fw-normal ms-2" id="attestProgressBadge"></span>
                    </p>
                    <p class="small text-muted mb-3"><?= lang('Clergy.transferAttestCanonicalNote') ?></p>

                    <div id="attestAlreadyWarning" class="alert alert-warning py-2 small d-none" role="alert">
                        <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
                        <?= lang('Clergy.transferAlreadyAttestedWarning') ?>
                    </div>

                    <div id="attestExistingBox" class="mb-3 d-none">
                        <div class="small fw-semibold mb-1"><?= lang('Clergy.transferRecordedAttestations') ?></div>
                        <ul id="attestExistingList" class="list-group list-group-flush small border rounded"></ul>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-5">
                            <label for="attestMeetingDate" class="form-label"><?= lang('Clergy.transferMeetingDateLabel') ?> <span class="text-danger">*</span></label>
                            <input type="date" class="form-control" id="attestMeetingDate" name="meeting_date" max="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-md-7">
                            <label for="attestMinutesRef" class="form-label"><?= lang('Clergy.transferMinutesRefLabel') ?> <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="attestMinutesRef" name="minutes_reference" maxlength="255" required
                                placeholder="<?= esc(lang('Clergy.transferMinutesRefPlaceholder')) ?>">
                        </div>
                    </div>

                    <div class="mb-3 d-none" id="attestReasonGroup">
                        <label for="attestReasonSelect" class="form-label"><?= lang('Clergy.transferReasonLabel') ?> <span class="text-danger">*</span></label>
                        <select class="form-select" id="attestReasonSelect" name="reason_code"></select>
                    </div>

                    <div class="mb-3">
                        <label for="attestEvidenceRef" class="form-label"><?= lang('Clergy.fieldEvidenceReference') ?> <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="attestEvidenceRef" name="evidence_reference" maxlength="255" required>
                    </div>

                    <div id="attestIssueFields" class="d-none">
                        <div class="mb-3">
                            <label for="attestPensionRef" class="form-label"><?= lang('Clergy.transferPensionRefLabel') ?> <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="attestPensionRef" name="pension_statement_reference" maxlength="255">
                        </div>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" value="1" id="attestGoodStandingCert" name="good_standing_certified">
                            <label class="form-check-label" for="attestGoodStandingCert">
                                <?= lang('Clergy.transferGoodStandingCertificationText') ?>
                            </label>
                        </div>
                    </div>

                    <div id="attestAcceptFields" class="d-none">
                        <div class="mb-3">
                            <label for="attestReceivedOn" class="form-label"><?= lang('Clergy.transferReceivedOnLabel') ?></label>
                            <input type="date" class="form-control" id="attestReceivedOn" name="received_on" max="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" value="1" id="attestPriorRefusalCleared" name="prior_refusal_cleared">
                            <label class="form-check-label" for="attestPriorRefusalCleared">
                                <?= lang('Clergy.transferPriorRefusalClearanceText') ?>
                            </label>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                    <button type="submit" class="btn btn-outline-primary">
                        <i class="bi bi-pen me-1" aria-hidden="true"></i><?= lang('Clergy.transferActionRecordAttestation') ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
