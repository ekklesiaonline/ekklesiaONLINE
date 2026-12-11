<?php
/**
 * Delivery tracking modal for recording delivery of issued Letters Dimissory
 * to the transferring cleric.
 *
 * Required variables:
 * - array $delivery_methods Allowed delivery_method codes
 */
$methods = $delivery_methods ?? ['portal_and_email', 'email', 'certified_mail', 'in_person', 'courier'];
?>
<div class="modal fade" id="deliverTransferModal" tabindex="-1" aria-labelledby="deliverTransferModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="deliverTransferForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title" id="deliverTransferModalLabel">
                        <i class="bi bi-send-check me-1" aria-hidden="true"></i><?= lang('Clergy.transferDeliverModalTitle') ?>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= esc(lang('App.close')) ?>"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="deliverTransferId" value="">
                    <p class="mb-3"><strong><?= lang('Clergy.transferClericLabel') ?>:</strong> <span id="deliverClericName"></span></p>
                    <div class="mb-3">
                        <label for="deliverMethodSelect" class="form-label">Delivery Method <span class="text-danger">*</span></label>
                        <select class="form-select" id="deliverMethodSelect" name="delivery_method" required>
                            <?php foreach ($methods as $m): ?>
                                <option value="<?= esc($m, 'attr') ?>"><?= esc(lang('Clergy.transferDelivery.' . (string) $m)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="deliverReferenceInput" class="form-label">Delivery / Tracking Reference</label>
                        <input type="text" class="form-control" id="deliverReferenceInput" name="delivery_reference" maxlength="255" placeholder="Tracking number, receipt, or hand-delivery note">
                    </div>
                    <div class="mb-3">
                        <label for="deliverDateInput" class="form-label">Delivered On</label>
                        <input type="date" class="form-control" id="deliverDateInput" name="delivered_at" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>">
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" value="1" id="deliverResendNotice" name="resend_notice">
                        <label class="form-check-label" for="deliverResendNotice">
                            Resend issued notice email to the cleric
                        </label>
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
