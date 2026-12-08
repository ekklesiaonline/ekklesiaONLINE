<?php
/**
 * Required variables: none (populated dynamically via data-* attributes on trigger buttons).
 */
?>
<div class="modal fade" id="issueLettersModal" tabindex="-1" aria-labelledby="issueLettersModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <form id="issueLettersForm">
                <div class="modal-header">
                    <h5 class="modal-title" id="issueLettersModalLabel">
                        <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i><?= lang('Clergy.transferIssueModalTitle') ?>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= esc(lang('App.close')) ?>"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="transfer_id" id="issueTransferId" value="">
                    <p class="mb-2">
                        <strong><?= lang('Clergy.transferClericLabel') ?>:</strong> <span id="issueClericName"></span>
                        <span class="text-muted ms-2" id="issueRouteSummary"></span>
                    </p>
                    <div id="issueDisciplineWarning" class="alert alert-warning d-none" role="alert">
                        <strong><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i><?= lang('Clergy.transferDisciplineHistoryHeading') ?></strong>
                        <ul class="mb-0 mt-1 small" id="issueDisciplineList"></ul>
                    </div>
                    <div class="mb-3">
                        <label for="issueLettersEvidence" class="form-label"><?= lang('Clergy.transferLettersEvidenceLabel') ?> <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="issueLettersEvidence" name="letters_evidence_reference" maxlength="255" required
                            placeholder="<?= esc(lang('Clergy.transferLettersEvidencePlaceholder')) ?>">
                    </div>
                    <div class="mb-3">
                        <label for="issuePensionStatementRef" class="form-label"><?= lang('Clergy.transferPensionRefLabel') ?> <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="issuePensionStatementRef" name="pension_statement_reference" maxlength="255" required
                            placeholder="<?= esc(lang('Clergy.transferPensionRefPlaceholder')) ?>">
                        <div class="form-text"><?= lang('Clergy.transferPensionRefHelp') ?></div>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" value="1" id="issueGoodStandingCert" name="good_standing_certified" required>
                        <label class="form-check-label" for="issueGoodStandingCert">
                            <?= lang('Clergy.transferGoodStandingCertificationText') ?>
                        </label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                    <button type="submit" class="btn btn-outline-primary">
                        <i class="bi bi-check2-circle me-1" aria-hidden="true"></i><?= lang('Clergy.transferActionIssue') ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
