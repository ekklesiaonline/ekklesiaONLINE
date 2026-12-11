<?php
/**
 * Draft preparation modal for staging CPG and Letters Dimissory references
 * prior to Ordinary / Standing Committee issuance.
 *
 * Required variables: none (populated dynamically via data-* attributes).
 */
?>
<div class="modal fade" id="prepareTransferModal" tabindex="-1" aria-labelledby="prepareTransferModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="prepareTransferForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title" id="prepareTransferModalLabel">
                        <i class="bi bi-clipboard-check me-1" aria-hidden="true"></i><?= lang('Clergy.transferPrepareModalTitle') ?>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= esc(lang('App.close')) ?>"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="prepareTransferId" value="">
                    <p class="mb-3"><strong><?= lang('Clergy.transferClericLabel') ?>:</strong> <span id="prepareClericName"></span></p>
                    <div class="mb-3">
                        <label for="preparePensionRef" class="form-label"><?= lang('Clergy.transferPensionRefLabel') ?></label>
                        <input type="text" class="form-control" id="preparePensionRef" name="pension_statement_reference" maxlength="255">
                    </div>
                    <div class="mb-3">
                        <label for="prepareLettersRef" class="form-label"><?= lang('Clergy.transferLettersRefLabel') ?></label>
                        <input type="text" class="form-control" id="prepareLettersRef" name="letters_evidence_reference" maxlength="255">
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
