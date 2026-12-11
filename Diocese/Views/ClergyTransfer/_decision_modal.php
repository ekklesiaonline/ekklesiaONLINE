<?php
/**
 * Generic canonical decision modal (Refuse, Decline, Hold, Resume, Withdraw).
 *
 * Required variables: none (populated dynamically via JS).
 */
?>
<div class="modal fade" id="decisionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="decisionForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title" id="decisionModalTitle"></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= esc(lang('App.close')) ?>"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="decisionUrl">
                    <div class="mb-3 d-none" id="decisionReasonGroup">
                        <label for="decisionReasonSelect" class="form-label"><?= lang('Clergy.transferReasonLabel') ?> <span class="text-danger">*</span></label>
                        <select class="form-select" id="decisionReasonSelect" name="reason_code"></select>
                    </div>
                    <div class="mb-3">
                        <label for="decisionEvidenceInput" class="form-label"><?= lang('Clergy.fieldEvidenceReference') ?> <span class="text-danger" id="decisionEvidenceReqMark">*</span></label>
                        <input type="text" class="form-control" id="decisionEvidenceInput" name="evidence_reference" maxlength="255" required>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                    <button type="submit" class="btn btn-outline-danger" id="decisionSubmitBtn"><?= lang('App.confirm') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
