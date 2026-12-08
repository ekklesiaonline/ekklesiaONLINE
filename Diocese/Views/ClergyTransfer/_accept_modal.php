<?php
/**
 * Required variables: none (populated dynamically via data-* attributes on trigger buttons).
 */
?>
<div class="modal fade" id="acceptLettersModal" tabindex="-1" aria-labelledby="acceptLettersModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <form id="acceptLettersForm">
                <div class="modal-header">
                    <h5 class="modal-title" id="acceptLettersModalLabel">
                        <i class="bi bi-patch-check me-1" aria-hidden="true"></i><?= lang('Clergy.transferAcceptModalTitle') ?>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= esc(lang('App.close')) ?>"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="transfer_id" id="acceptTransferId" value="">
                    <p class="mb-2">
                        <strong><?= lang('Clergy.transferClericLabel') ?>:</strong> <span id="acceptClericName"></span>
                        <span class="text-muted ms-2" id="acceptRouteSummary"></span>
                    </p>

                    <div id="acceptConsequencesBox" class="alert alert-info d-none" role="alert">
                        <strong><i class="bi bi-info-circle me-1" aria-hidden="true"></i><?= lang('Clergy.transferCascadePreviewHeading') ?></strong>
                        <ul class="mb-0 mt-1 small" id="acceptConsequencesList"></ul>
                    </div>

                    <div id="acceptStaffWarningBox" class="alert alert-warning d-none" role="alert">
                        <strong><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i><?= lang('Clergy.transferStaffWarningHeading') ?></strong>
                        <div class="small mt-1" id="acceptStaffWarningText"></div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="acceptReceivedOn" class="form-label"><?= lang('Clergy.transferReceivedOnLabel') ?></label>
                            <input type="date" class="form-control" id="acceptReceivedOn" name="received_on" max="<?= date('Y-m-d') ?>">
                            <div class="form-text"><?= lang('Clergy.transferReceivedOnHelp') ?></div>
                        </div>
                        <div class="col-md-6">
                            <label for="acceptEvidenceRef" class="form-label"><?= lang('Clergy.transferAcceptanceEvidenceLabel') ?> <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="acceptEvidenceRef" name="acceptance_evidence_reference" maxlength="255" required
                                placeholder="<?= esc(lang('Clergy.transferAcceptanceEvidencePlaceholder')) ?>">
                        </div>
                    </div>

                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" value="1" id="acceptPriorRefusalCleared" name="prior_refusal_cleared" required>
                        <label class="form-check-label" for="acceptPriorRefusalCleared">
                            <?= lang('Clergy.transferPriorRefusalClearanceText') ?>
                        </label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                    <button type="submit" class="btn btn-outline-success">
                        <i class="bi bi-check2-all me-1" aria-hidden="true"></i><?= lang('Clergy.transferActionAccept') ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
