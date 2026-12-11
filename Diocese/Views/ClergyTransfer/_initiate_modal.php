<?php
/**
 * Diocesan-office intake modal for initiating a Letters Dimissory transfer
 * (Canons III.9.4.a / III.7.6.b.1).
 *
 * Required variables:
 * - int   $diocese_id
 * - array $dioceses              List of target dioceses [{id, name}]
 * - array $signification_methods Allowed signification_method codes
 */
$methods = $signification_methods ?? ['written_letter', 'email', 'in_person', 'portal'];
?>
<div class="modal fade" id="initiateTransferModal" tabindex="-1" aria-labelledby="initiateTransferModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <form id="initiateTransferForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title" id="initiateTransferModalLabel">
                        <i class="bi bi-envelope-plus me-1" aria-hidden="true"></i><?= lang('Clergy.transferInitiateModalTitle') ?>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= esc(lang('App.close')) ?>"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="from_diocese_id" id="initiateFromDioceseId" value="<?= (int) ($diocese_id ?? 0) ?>">
                    <input type="hidden" name="person_id" id="initiatePersonId" value="">

                    <div class="mb-3">
                        <label for="initiateClergySearchInput" class="form-label"><?= lang('Clergy.transferSearchResidentClergy') ?> <span class="text-danger">*</span></label>
                        <div class="input-group input-group-sm">
                            <input type="text" class="form-control" id="initiateClergySearchInput" placeholder="<?= esc(lang('Clergy.transferSearchPlaceholder'), 'attr') ?>">
                            <button type="button" class="btn btn-outline-primary" id="btnInitiateClergySearch">
                                <i class="bi bi-search me-1" aria-hidden="true"></i><?= lang('App.search') ?>
                            </button>
                        </div>
                        <div id="initiateClergyResults" class="list-group mt-2 d-none"></div>
                        <div id="initiateSelectedCleric" class="alert alert-light border mt-2 mb-0 py-2 d-none small"></div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="initiateToDiocese" class="form-label">Receiving Diocese <span class="text-danger">*</span></label>
                            <select class="form-select form-select-sm" id="initiateToDiocese" name="to_diocese_id" required>
                                <option value="">Select receiving diocese...</option>
                                <?php foreach (($dioceses ?? []) as $d): ?>
                                    <option value="<?= (int) ($d['id'] ?? 0) ?>"><?= esc((string) ($d['name'] ?? '')) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="initiateToParish" class="form-label">Target Parish (Optional)</label>
                            <select class="form-select form-select-sm" id="initiateToParish" name="to_parish_id" disabled>
                                <option value="">Select receiving diocese first...</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" value="1" id="initiateCalledToCure" name="called_to_cure">
                        <label class="form-check-label" for="initiateCalledToCure">
                            Cleric has been called to a cure or ecclesiastical office in the receiving diocese
                        </label>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label for="initiateSignifiedOn" class="form-label">Signified On <span class="text-danger">*</span></label>
                            <input type="date" class="form-control form-control-sm" id="initiateSignifiedOn" name="signified_on" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-md-4">
                            <label for="initiateSignificationMethod" class="form-label">Signification Method <span class="text-danger">*</span></label>
                            <select class="form-select form-select-sm" id="initiateSignificationMethod" name="signification_method" required>
                                <?php foreach ($methods as $m): ?>
                                    <option value="<?= esc($m, 'attr') ?>"><?= esc(lang('Clergy.transferSignification.' . (string) $m)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label for="initiateRequestEvidence" class="form-label">Signification Evidence Ref <span class="text-danger">*</span></label>
                            <input type="text" class="form-control form-control-sm" id="initiateRequestEvidence" name="request_evidence_reference" maxlength="255" placeholder="e.g. Signed Letter #2026-14" required>
                        </div>
                    </div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="initiatePensionRef" class="form-label">CPG Statement Reference (Optional)</label>
                            <input type="text" class="form-control form-control-sm" id="initiatePensionRef" name="pension_statement_reference" maxlength="255">
                        </div>
                        <div class="col-md-6">
                            <label for="initiateLettersRef" class="form-label">Draft Letters Reference (Optional)</label>
                            <input type="text" class="form-control form-control-sm" id="initiateLettersRef" name="letters_evidence_reference" maxlength="255">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                    <button type="submit" class="btn btn-outline-primary">
                        <i class="bi bi-check2-circle me-1" aria-hidden="true"></i><?= lang('Clergy.transferInitiateAction') ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
