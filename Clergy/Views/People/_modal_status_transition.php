<?php
/*
 * Partial: canonical membership-status transition modal.
 * Required: $can_edit_register, $profileId, $person (affiliation row), $status_options
 * Submit handler lives in _scripts_membership.php.
 */
$can_edit_register = $can_edit_register ?? false;
$status_options = $status_options ?? [];
$currentStatus = strtolower(trim((string) ($person['membership_status'] ?? 'visitor')));
?>
<?php if ($can_edit_register && $profileId > 0 && $status_options !== []): ?>
<div class="modal fade" id="statusTransitionModal" tabindex="-1" aria-labelledby="statusTransitionModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="statusTransitionModalLabel"><?= lang('People.changeMembershipStatusTitle') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= esc(lang('App.close'), 'attr') ?>"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted"><?= lang('People.changeMembershipStatusIntro') ?></p>
                <div class="mb-3">
                    <label for="statusTransitionSelect" class="form-label"><?= lang('People.newMembershipStatus') ?></label>
                    <select class="form-select" id="statusTransitionSelect">
                        <?php foreach ($status_options as $statusOption): ?>
                            <?php if ($statusOption === $currentStatus) {
                                continue;
                            } ?>
                            <option value="<?= esc($statusOption, 'attr') ?>"><?= esc(\App\Services\MembershipStatusService::label($statusOption)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-2">
                    <label for="statusTransitionReason" class="form-label"><?= lang('People.statusReasonLabel') ?></label>
                    <textarea class="form-control" id="statusTransitionReason" rows="3" maxlength="500"></textarea>
                    <div class="form-text" id="statusTransitionReasonHint"><?= lang('People.statusReasonOptionalHint') ?></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                <button type="button" class="btn btn-primary" id="confirmStatusTransitionBtn"
                    data-url="<?= base_url('people/transition-status/' . $profileId) ?>">
                    <?= lang('People.confirmStatusTransition') ?>
                </button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>
