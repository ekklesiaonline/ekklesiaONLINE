<?php
/**
 * Receiving-diocese presentation / receipt date modal.
 *
 * Required variables: none (populated dynamically via data-* attributes).
 */
?>
<div class="modal fade" id="receiveLettersModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="receiveLettersForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title"><?= lang('Clergy.transferActionMarkReceived') ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= esc(lang('App.close')) ?>"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="receiveTransferId">
                    <div class="mb-3">
                        <label for="receiveDateInput" class="form-label"><?= lang('Clergy.transferReceivedOnLabel') ?> <span class="text-danger">*</span></label>
                        <input type="date" class="form-control" id="receiveDateInput" name="received_on" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required>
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
