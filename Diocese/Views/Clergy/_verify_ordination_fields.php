<?php
/**
 * Shared ordination-verification fields.
 * Optional view data: preferredOrdinationOrder. Expects a person_id input in the parent form.
 */
?>
<div class="col-12">
    <label class="form-label d-block"><?= lang('Clergy.fieldOrderCode') ?> <span class="text-danger">*</span></label>
    <div class="d-flex flex-wrap gap-3" role="radiogroup" aria-label="<?= esc(lang('Clergy.fieldOrderCode'), 'attr') ?>">
        <div class="form-check">
            <input class="form-check-input" type="radio" name="order_code" id="ordinationOrderDeacon" value="deacon" <?= ($preferredOrdinationOrder ?? '') === 'deacon' ? 'checked' : '' ?> required>
            <label class="form-check-label" for="ordinationOrderDeacon"><?= lang('Clergy.order.deacon') ?></label>
        </div>
        <div class="form-check">
            <input class="form-check-input" type="radio" name="order_code" id="ordinationOrderPriest" value="priest" <?= ($preferredOrdinationOrder ?? '') === 'priest' ? 'checked' : '' ?> required>
            <label class="form-check-label" for="ordinationOrderPriest"><?= lang('Clergy.order.priest') ?></label>
        </div>
        <div class="form-check">
            <input class="form-check-input" type="radio" name="order_code" id="ordinationOrderBishop" value="bishop" <?= ($preferredOrdinationOrder ?? '') === 'bishop' ? 'checked' : '' ?> required>
            <label class="form-check-label" for="ordinationOrderBishop"><?= lang('Clergy.order.bishop') ?></label>
        </div>
    </div>
    <div class="form-text"><?= lang('Clergy.ordinationOrderHelp') ?></div>
</div>
<div class="col-6 ordination-deacon-track-wrap d-none" data-ordination-deacon-track-wrap>
    <label class="form-label"><?= lang('Clergy.fieldDeaconTrack') ?> <span class="text-danger">*</span></label>
    <select class="form-select form-select-sm" name="deacon_track" disabled>
        <option value=""></option>
        <option value="vocational"><?= lang('Clergy.track.vocational') ?></option>
        <option value="transitional"><?= lang('Clergy.track.transitional') ?></option>
    </select>
</div>
<div class="col-6">
    <label class="form-label"><?= lang('Clergy.fieldOrdainedOn') ?> <span class="text-danger">*</span></label>
    <input type="date" class="form-control form-control-sm" name="ordained_on" required>
</div>
<div class="col-12">
    <label class="form-label"><?= lang('Clergy.fieldEvidenceReference') ?> <span class="text-danger">*</span></label>
    <input type="text" class="form-control form-control-sm" name="evidence_reference" maxlength="255" required aria-describedby="ordinationEvidenceHelp">
    <div class="form-text" id="ordinationEvidenceHelp"><?= lang('Clergy.evidenceReferenceHelp') ?></div>
</div>
