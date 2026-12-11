<?php
/**
 * Canon III.9.4.e Certificate of Canonical Transfer issuance modal.
 *
 * Required variables: none (populated dynamically via data-* attributes).
 */
?>
<div class="modal fade" id="issueCertificateModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="issueCertificateForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title"><?= lang('Clergy.transferCertificateModalTitle') ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= esc(lang('App.close')) ?>"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="certificateTransferId">
                    <p class="mb-2"><strong><?= lang('Clergy.transferClericLabel') ?>:</strong> <span id="certificateClericName"></span></p>
                    <div class="mb-3">
                        <label for="certificateIssuedOnInput" class="form-label"><?= lang('Clergy.transferCertificateDateLabel') ?> <span class="text-danger">*</span></label>
                        <input type="date" class="form-control" id="certificateIssuedOnInput" name="certificate_issued_on" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                    <button type="submit" class="btn btn-outline-success"><?= lang('Clergy.transferActionIssueCertificate') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
