<?php
/**
 * Canonical Letters Dimissory / Certificate of Canonical Transfer preview modal.
 *
 * Required variables: none (populated dynamically via data-* attributes).
 */
?>
<div class="modal fade" id="canonicalDocModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><?= lang('Clergy.transferViewCanonicalText') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= esc(lang('App.close')) ?>"></button>
            </div>
            <div class="modal-body">
                <div id="canonicalLettersBlock" class="mb-3 d-none">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h6 class="mb-0"><?= lang('Clergy.transferLettersHeading') ?></h6>
                        <a href="#" target="_blank" rel="noopener" id="canonicalPrintLettersLink" class="btn btn-outline-primary btn-sm d-none">
                            <i class="bi bi-printer me-1" aria-hidden="true"></i><?= lang('Clergy.transferPrintDocument') ?>
                        </a>
                    </div>
                    <blockquote class="blockquote small border-start border-3 ps-3" id="canonicalLettersText"></blockquote>
                </div>
                <div id="canonicalCertBlock" class="d-none">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h6 class="mb-0"><?= lang('Clergy.transferCertificateHeading') ?></h6>
                        <a href="#" target="_blank" rel="noopener" id="canonicalPrintCertLink" class="btn btn-outline-success btn-sm d-none">
                            <i class="bi bi-printer me-1" aria-hidden="true"></i><?= lang('Clergy.transferPrintDocument') ?>
                        </a>
                    </div>
                    <blockquote class="blockquote small border-start border-3 border-success ps-3" id="canonicalCertText"></blockquote>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.close') ?></button>
            </div>
        </div>
    </div>
</div>
