<?= $this->extend('Diocese\Views\layouts/main') ?>

<?= $this->section('content') ?>

<div class="d-flex justify-content-start align-items-center gap-2 mb-3">
    <a href="<?= base_url('diocese/clergy') ?>" class="btn btn-secondary">
        <i class="bi bi-arrow-left" aria-hidden="true"></i> <?= lang('Clergy.backToClergy') ?>
    </a>
    <a href="<?= base_url('diocese/clergy/' . (int) $clergy['id'] . '/edit') ?>" class="btn btn-outline-primary">
        <i class="bi bi-pencil" aria-hidden="true"></i> <?= lang('App.edit') ?>
    </a>
</div>

<?php
$portalAccess = (string) ($clergy['portal_access'] ?? 'none');
$portalColor = ['enabled' => 'success', 'invited' => 'warning', 'none' => 'secondary'][$portalAccess] ?? 'secondary';
$activeColor = (int) ($clergy['active'] ?? 0) === 1 ? 'success' : 'secondary';
$fullName = trim((string) ($clergy['first_name'] ?? '') . ' ' . (string) ($clergy['middle_name'] ?? '') . ' ' . (string) ($clergy['last_name'] ?? ''));
$fullName = preg_replace('/\s+/', ' ', $fullName);
?>

<div class="row">
    <div class="col-lg-6">
        <div class="card mb-3">
            <div class="card-body">
                <h5 class="card-title"><?= esc($fullName) ?></h5>
                <dl class="row mb-0">
                    <dt class="col-sm-5"><?= lang('Clergy.email') ?></dt>
                    <dd class="col-sm-7"><?= esc($identity['secret'] ?? '-') ?></dd>
                    <dt class="col-sm-5"><?= lang('Clergy.colPortalAccess') ?></dt>
                    <dd class="col-sm-7"><span class="badge border border-<?= $portalColor ?> text-<?= $portalColor ?> fw-normal"><?= esc($portalAccess) ?></span></dd>
                    <dt class="col-sm-5"><?= lang('Clergy.colStatus') ?></dt>
                    <dd class="col-sm-7"><span class="badge border border-<?= $activeColor ?> text-<?= $activeColor ?> fw-normal"><?= (int) ($clergy['active'] ?? 0) === 1 ? lang('Clergy.statusActive') : lang('Clergy.statusDisabled') ?></span></dd>
                    <dt class="col-sm-5"><?= lang('Clergy.colInvitationSent') ?></dt>
                    <dd class="col-sm-7"><?= esc($identity['invitation_sent_at'] ?? '-') ?></dd>
                </dl>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-body">
                <h6 class="card-subtitle mb-2 text-muted"><?= lang('Clergy.accountActions') ?></h6>
                <div class="d-flex flex-wrap gap-2">
                    <?php if ($portalAccess !== 'enabled' && (int) ($clergy['active'] ?? 0) === 1): ?>
                        <form action="<?= base_url('diocese/clergy/' . (int) $clergy['id'] . '/resend-invitation') ?>" method="post" class="m-0"><?= csrf_field() ?>
                            <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-envelope-paper" aria-hidden="true"></i> <?= lang('Clergy.actionResendInvitation') ?></button>
                        </form>
                    <?php endif; ?>
                    <?php if ((int) ($clergy['active'] ?? 0) === 1): ?>
                        <form action="<?= base_url('diocese/clergy/' . (int) $clergy['id'] . '/deactivate') ?>" method="post" class="m-0" onsubmit="return confirm('<?= esc(lang(!empty($canonical['offices']) ? 'Clergy.confirmDisablePortalAccessWithOffices' : 'Clergy.confirmDisablePortalAccess'), 'js') ?>');"><?= csrf_field() ?>
                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-slash-circle" aria-hidden="true"></i> <?= lang('Clergy.actionDisablePortalAccess') ?></button>
                        </form>
                    <?php else: ?>
                        <form action="<?= base_url('diocese/clergy/' . (int) $clergy['id'] . '/reactivate') ?>" method="post" class="m-0" onsubmit="return confirm('<?= esc(lang('Clergy.confirmEnablePortalAccess'), 'js') ?>');"><?= csrf_field() ?>
                            <button type="submit" class="btn btn-sm btn-outline-success"><i class="bi bi-check-circle" aria-hidden="true"></i> <?= lang('Clergy.actionEnablePortalAccess') ?></button>
                        </form>
                    <?php endif; ?>
                </div>
                <small class="text-muted d-block mt-2"><?= lang('Clergy.disablePortalAccessHelp') ?></small>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <?php if (isset($canonical['ordinary_installed']) && $canonical['ordinary_installed'] === false): ?>
            <div class="alert alert-danger mb-3" role="alert">
                <strong><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i> <?= lang('Clergy.ordinaryVacantTitle') ?></strong><br>
                <?= lang('Clergy.ordinaryVacantBody') ?>
            </div>
        <?php elseif (empty($canonical['can_verify_ordination']) && empty($canonical['can_manage_appointments'])): ?>
            <div class="alert alert-info mb-3" role="alert">
                <i class="bi bi-info-circle me-1" aria-hidden="true"></i> <?= lang('Clergy.ordinaryRequiredNotice') ?> <?= lang('Clergy.ordinaryDelegationHint') ?>
            </div>
        <?php endif; ?>
        <div class="card mb-3">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="card-subtitle mb-0 text-muted"><?= lang('Clergy.ordinationSummary') ?></h6>
                    <?php if (!empty($canonical['can_verify_ordination']) && (int) ($clergy['person_id'] ?? 0) > 0): ?>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#verifyOrdinationDetailModal">
                            <i class="bi bi-patch-check" aria-hidden="true"></i> <?= lang('Clergy.actionVerify') ?>
                        </button>
                    <?php endif; ?>
                </div>
                <?php if (!empty($canonical['ordinations'])): ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($canonical['ordinations'] as $ordination): ?>
                            <?php
                            $ordColor = ($ordination['verification_status'] ?? '') === 'verified' ? 'primary' : 'secondary';
                            $ordNeedsDate = ($ordination['verification_status'] ?? '') === 'verified'
                                && trim((string) ($ordination['ordained_on'] ?? '')) === '';
                            ?>
                            <li class="list-group-item px-0">
                                <div class="d-flex justify-content-between align-items-center">
                                    <span><?= esc($ordination['order_code'] ?? '-') ?><?= trim((string) ($ordination['deacon_track'] ?? '')) !== '' ? ' · ' . esc($ordination['deacon_track']) : '' ?></span>
                                    <span class="d-flex align-items-center gap-2">
                                        <span class="badge border border-<?= $ordColor ?> text-<?= $ordColor ?> fw-normal"><?= esc($ordination['verification_status'] ?? '') ?></span>
                                        <?php if ($ordNeedsDate && !empty($canonical['can_verify_ordination'])): ?>
                                            <button type="button" class="btn btn-sm btn-outline-warning complete-ordination-date-btn"
                                                data-order-code="<?= esc((string) ($ordination['order_code'] ?? ''), 'attr') ?>"
                                                data-order-label="<?= esc(lang('Clergy.order.' . (string) ($ordination['order_code'] ?? '')), 'attr') ?>"
                                                data-bs-toggle="modal" data-bs-target="#completeOrdinationDateModal">
                                                <?= lang('Clergy.actionCompleteOrdinationDate') ?>
                                            </button>
                                        <?php endif; ?>
                                    </span>
                                </div>
                                <small class="text-muted d-block">
                                    <?= esc($ordination['ordained_on'] ?? '—') ?>
                                    <?php if (trim((string) ($ordination['evidence_reference'] ?? '')) !== ''): ?> · <?= esc(lang('Clergy.fieldEvidenceReference')) ?>: <?= esc($ordination['evidence_reference']) ?><?php endif; ?>
                                </small>
                                <?php if (trim((string) ($ordination['date_completion_evidence_reference'] ?? '')) !== ''): ?>
                                    <small class="text-muted d-block">
                                        <?= esc(lang('Clergy.fieldDateCompletionEvidenceReference')) ?>: <?= esc($ordination['date_completion_evidence_reference']) ?><?= trim((string) ($ordination['date_completed_at'] ?? '')) !== '' ? ' · ' . esc($ordination['date_completed_at']) : '' ?>
                                    </small>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="text-muted mb-0 small"><?= lang('Clergy.noOrdinations') ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="card-subtitle mb-0 text-muted"><?= lang('Clergy.standingSummary') ?></h6>
                    <?php if (!empty($canonical['can_verify_ordination']) && (int) ($clergy['person_id'] ?? 0) > 0): ?>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#recordStandingModal">
                            <i class="bi bi-plus-circle" aria-hidden="true"></i> <?= lang('Clergy.actionRecordStanding') ?>
                        </button>
                    <?php endif; ?>
                </div>
                <?php if (!empty($canonical['standings'])): ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($canonical['standings'] as $standing): ?>
                            <?php
                            $stCode = strtolower((string) ($standing['status_code'] ?? ''));
                            $stColor = in_array($stCode, ['suspended', 'inhibited'], true) ? 'danger' : 'success';
                            $today = date('Y-m-d');
                            $standingActive = ($standing['effective_from'] ?? '') <= $today
                                && (($standing['effective_to'] ?? null) === null || $standing['effective_to'] >= $today);
                            $liftable = ! empty($canonical['can_lift']) && $standingActive
                                && in_array($stCode, ['suspended', 'inhibited'], true)
                                && empty($standing['lifted_at']);
                            ?>
                            <li class="list-group-item px-0">
                                <div class="d-flex justify-content-between align-items-center">
                                    <span><?= esc($standing['status_code'] ?? '-') ?></span>
                                    <span class="d-flex align-items-center gap-2">
                                        <span class="badge border border-<?= $stColor ?> text-<?= $stColor ?> fw-normal"><?= esc($standing['effective_from'] ?? '') ?><?= ($standing['effective_to'] ?? null) !== null ? ' – ' . esc($standing['effective_to']) : '' ?></span>
                                        <?php if ($liftable): ?>
                                            <button type="button" class="btn btn-sm btn-outline-warning lift-standing-btn"
                                                data-standing-id="<?= (int) $standing['id'] ?>"
                                                data-status-code="<?= esc($stCode, 'attr') ?>">
                                                <?= lang('Clergy.actionLiftSuspension') ?>
                                            </button>
                                        <?php endif; ?>
                                    </span>
                                </div>
                                <?php if (trim((string) ($standing['evidence_reference'] ?? '')) !== ''): ?>
                                    <small class="text-muted d-block"><?= esc(lang('Clergy.fieldEvidenceReference')) ?>: <?= esc($standing['evidence_reference']) ?></small>
                                <?php endif; ?>
                                <?php if (trim((string) ($standing['lift_evidence_reference'] ?? '')) !== ''): ?>
                                    <small class="text-muted d-block"><?= esc(lang('Clergy.actionLiftSuspension')) ?>: <?= esc($standing['lifted_at'] ?? '') ?> · <?= esc($standing['lift_evidence_reference']) ?></small>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="text-muted mb-0 small"><?= lang('Clergy.noStanding') ?></p>
                <?php endif; ?>
                <small class="text-muted d-block mt-2"><?= lang('Clergy.canonicalFieldsReadOnlyHelp') ?></small>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="card-subtitle mb-0 text-muted"><?= lang('Clergy.detailOfficeHistory') ?></h6>
                    <?php if (!empty($canonical['can_manage_appointments'])): ?>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#appointOfficeModal">
                            <i class="bi bi-person-plus" aria-hidden="true"></i> <?= lang('Clergy.actionAppointOffice') ?>
                        </button>
                    <?php endif; ?>
                </div>
                <?php if (!empty($canonical['offices'])): ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($canonical['offices'] as $office): ?>
                            <?php
                            $today = date('Y-m-d');
                            $officeStatus = ($office['revoked_at'] ?? null) !== null ? 'revoked'
                                : (($office['approved_at'] ?? null) === null ? 'pending'
                                : (((int) ($office['active'] ?? 0) !== 1
                                    || (($office['ended_at'] ?? null) !== null && $office['ended_at'] < $today)) ? 'ended'
                                : ((($office['started_at'] ?? null) !== null && $office['started_at'] > $today) ? 'upcoming' : 'active')));
                            $officeColor = ['active' => 'success', 'pending' => 'warning', 'upcoming' => 'info', 'ended' => 'secondary', 'revoked' => 'danger'][$officeStatus];
                            ?>
                            <li class="list-group-item px-0">
                                <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap">
                                    <span><?= esc($office['title'] ?? '') ?><small class="text-muted"> — <?= esc($office['parish_name'] ?? $office['deanery_name'] ?? lang('Clergy.scope.' . ($office['scope_type'] ?? 'diocese'))) ?></small></span>
                                    <span class="d-flex align-items-center gap-2">
                                        <span class="badge border border-<?= $officeColor ?> text-<?= $officeColor ?> fw-normal"><?= lang('Clergy.officeStatus.' . $officeStatus) ?></span>
                                        <?php if ($officeStatus === 'pending' && ($office['role_category'] ?? '') === 'clergy' && !empty($canonical['can_manage_appointments'])): ?>
                                            <?php if (isset(\App\Services\ClergyReviewService::OFFICE_PERMISSIONS[(string) ($office['role_code'] ?? '')])): ?>
                                            <button type="button" class="btn btn-outline-success btn-sm detail-office-approve-btn"
                                                data-url="<?= base_url('diocese/clergy-review/office/' . (int) $office['id'] . '/approve') ?>"
                                                data-name="<?= esc(($office['title'] ?? '') . ' — ' . ($office['parish_name'] ?? $office['deanery_name'] ?? lang('Clergy.scope.' . ($office['scope_type'] ?? 'diocese'))), 'attr') ?>">
                                                <?= lang('Clergy.actionApprove') ?>
                                            </button>
                                            <?php endif; ?>
                                            <button type="button" class="btn btn-outline-danger btn-sm detail-office-revoke-btn"
                                                data-url="<?= base_url('diocese/clergy-review/office/' . (int) $office['id'] . '/revoke') ?>">
                                                <?= lang('Clergy.actionRevoke') ?>
                                            </button>
                                        <?php endif; ?>
                                    </span>
                                </div>
                                <small class="text-muted d-block">
                                    <?= esc($office['role_code'] ?? '') ?> · <?= esc($office['started_at'] ?? '—') ?> – <?= esc($office['ended_at'] ?? '—') ?>
                                </small>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="text-muted mb-0 small"><?= lang('Clergy.noOffices') ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-body">
                <h6 class="card-subtitle mb-3 text-muted"><?= lang('Clergy.detailAppointments') ?></h6>
                <?php if (!empty($canonical['appointments'])): ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($canonical['appointments'] as $appt): ?>
                            <li class="list-group-item px-0">
                                <div class="d-flex justify-content-between align-items-center">
                                    <span><?= esc($appt['parish_name'] ?? '') ?><small class="text-muted"> — <?= esc($appt['appointment_type'] ?? '') ?></small></span>
                                    <span class="badge border border-secondary text-secondary fw-normal"><?= esc($appt['status'] ?? '') ?></span>
                                </div>
                                <small class="text-muted d-block">
                                    <?= esc($appt['started_on'] ?? '—') ?> – <?= esc($appt['ended_on'] ?? '—') ?><?= trim((string) ($appt['licensed_on'] ?? '')) !== '' ? ' · ' . esc(lang('Clergy.detailLicensedOn')) . ' ' . esc($appt['licensed_on']) : '' ?>
                                </small>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="text-muted mb-0 small"><?= lang('Clergy.noAppointments') ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-body">
                <h6 class="card-subtitle mb-3 text-muted"><?= lang('Clergy.detailGrants') ?></h6>
                <?php if (!empty($canonical['grants'])): ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($canonical['grants'] as $grant): ?>
                            <?php
                            $now = date('Y-m-d H:i:s');
                            $grantStatus = ($grant['revoked_at'] ?? null) !== null ? 'revoked'
                                : ((($grant['starts_at'] ?? null) !== null && $grant['starts_at'] > $now) ? 'scheduled'
                                : ((($grant['ends_at'] ?? null) !== null && $grant['ends_at'] < $now) ? 'expired' : 'active'));
                            $gColor = ['active' => 'success', 'scheduled' => 'info', 'expired' => 'secondary', 'revoked' => 'danger'][$grantStatus];
                            ?>
                            <li class="list-group-item px-0">
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="badge border border-secondary text-secondary fw-normal"><?= esc($grant['permission'] ?? '') ?></span>
                                    <span class="badge border border-<?= $gColor ?> text-<?= $gColor ?> fw-normal"><?= lang('Clergy.grantStatus.' . $grantStatus) ?></span>
                                </div>
                                <small class="text-muted d-block">
                                    <?= esc($grant['grant_type'] ?? '') ?> · <?= esc(lang('Clergy.colEnds')) ?> <?= esc($grant['ends_at'] ?? '—') ?><?php $gName = trim(($grant['grantor_first_name'] ?? '') . ' ' . ($grant['grantor_last_name'] ?? '')); if ($gName !== ''): ?> · <?= esc(lang('Clergy.colGrantedBy')) ?> <?= esc($gName) ?><?php endif; ?>
                                </small>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="text-muted mb-0 small"><?= lang('Clergy.noGrants') ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h6 class="card-subtitle mb-0 text-muted"><?= lang('Clergy.transfersTitle') ?></h6>
                    <a href="<?= base_url('diocese/clergy-review/transfers/' . (int) $dioceseId) ?>" class="btn btn-sm btn-outline-secondary">
                        <i class="bi bi-envelope-paper me-1" aria-hidden="true"></i><?= lang('Clergy.navClergyTransfers') ?>
                    </a>
                </div>
                <?php if (!empty($transfers)): ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($transfers as $tr): ?>
                            <?php
                            $trStatus = (string) ($tr['status_code'] ?? 'requested');
                            $trColor = match ($trStatus) {
                                'requested' => 'info',
                                'issued'    => 'primary',
                                'on_hold'   => 'warning',
                                'accepted'  => 'success',
                                'declined', 'refused', 'void' => 'danger',
                                default     => 'secondary',
                            };
                            ?>
                            <li class="list-group-item px-0">
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="small">
                                        <?= esc($tr['from_diocese_name'] ?? ('#' . (int) $tr['from_diocese_id'])) ?>
                                        <i class="bi bi-arrow-right mx-1" aria-hidden="true"></i>
                                        <?= esc($tr['to_diocese_name'] ?? ('#' . (int) $tr['to_diocese_id'])) ?>
                                    </span>
                                    <span class="badge border border-<?= $trColor ?> text-<?= $trColor ?> fw-normal">
                                        <?= esc(lang('Clergy.transferStatus.' . $trStatus)) ?>
                                    </span>
                                </div>
                                <small class="text-muted d-block">
                                    <?= esc((string) ($tr['accepted_on'] ?? $tr['issued_on'] ?? substr((string) ($tr['created_at'] ?? ''), 0, 10))) ?>
                                </small>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="text-muted mb-0 small"><?= lang('Clergy.transfersEmpty') ?></p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('modals') ?>
<div class="modal fade" id="liftStandingModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><?= lang('Clergy.liftModalTitle') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="liftNoStandingWarning" class="alert alert-warning alert-dismissible fade show d-none" role="alert">
                    <?= esc(lang('Clergy.liftNoStandingWarning')) ?>
                    <button type="button" class="btn-close" id="liftWarningDismiss" aria-label="Close"></button>
                </div>
                <div class="mb-3">
                    <label for="liftLiftedOn" class="form-label"><?= lang('Clergy.fieldLiftedOn') ?></label>
                    <input type="date" class="form-control" id="liftLiftedOn" max="<?= esc(date('Y-m-d')) ?>" value="<?= esc(date('Y-m-d')) ?>">
                </div>
                <div class="mb-0">
                    <label for="liftEvidence" class="form-label"><?= lang('Clergy.fieldEvidenceReference') ?></label>
                    <input type="text" class="form-control" id="liftEvidence" maxlength="255">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                <button type="button" class="btn btn-outline-warning" id="liftStandingSubmit"><?= lang('Clergy.actionLiftSuspension') ?></button>
            </div>
        </div>
    </div>
</div>

<?php if (!empty($canonical['can_verify_ordination']) && (int) ($clergy['person_id'] ?? 0) > 0): ?>
<?php $preferredOrdinationOrder = (string) ($canonical['preferred_ordination_order'] ?? ''); ?>
<div class="modal fade" id="verifyOrdinationDetailModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content detail-ajax-form ordination-verification-form" method="post" action="<?= base_url('diocese/clergy-review/ordination/' . (int) ($dioceseId ?? 0)) ?>"
              data-success-msg="<?= esc(lang('Clergy.ordinationVerified'), 'attr') ?>"
              data-fail-msg="<?= esc(lang('Clergy.ordinationVerifyFailed'), 'attr') ?>">
            <div class="modal-header">
                <h5 class="modal-title"><?= lang('Clergy.modalVerifyOrdinationTitle') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="person_id" value="<?= (int) ($clergy['person_id'] ?? 0) ?>">
                <div class="row g-2">
                    <?= view('Diocese\Views\Clergy\_verify_ordination_fields', ['preferredOrdinationOrder' => $preferredOrdinationOrder]) ?>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                <button type="submit" class="btn btn-outline-primary"><?= lang('Clergy.actionVerify') ?></button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="completeOrdinationDateModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content detail-ajax-form" method="post" action="<?= base_url('diocese/clergy-review/ordination/' . (int) ($dioceseId ?? 0) . '/complete-date') ?>"
              data-success-msg="<?= esc(lang('Clergy.ordinationDateCompleted'), 'attr') ?>"
              data-fail-msg="<?= esc(lang('Clergy.ordinationDateCompletionFailed'), 'attr') ?>">
            <div class="modal-header">
                <h5 class="modal-title"><?= lang('Clergy.modalCompleteOrdinationDateTitle') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="person_id" value="<?= (int) ($clergy['person_id'] ?? 0) ?>">
                <input type="hidden" name="order_code" value="">
                <p class="small text-muted"><?= lang('Clergy.completeOrdinationDateHelp') ?></p>
                <div class="row g-2">
                    <div class="col-12">
                        <label class="form-label"><?= lang('Clergy.fieldOrderCode') ?></label>
                        <input type="text" class="form-control form-control-sm" data-complete-order-label readonly>
                    </div>
                    <div class="col-6">
                        <label class="form-label"><?= lang('Clergy.fieldOrdainedOn') ?> <span class="text-danger">*</span></label>
                        <input type="date" class="form-control form-control-sm" name="ordained_on" required>
                    </div>
                    <div class="col-12">
                        <label class="form-label"><?= lang('Clergy.fieldEvidenceReference') ?> <span class="text-danger">*</span></label>
                        <input type="text" class="form-control form-control-sm" name="evidence_reference" maxlength="255" required aria-describedby="completeOrdinationEvidenceHelp">
                        <div class="form-text" id="completeOrdinationEvidenceHelp"><?= lang('Clergy.evidenceReferenceHelp') ?></div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                <button type="submit" class="btn btn-outline-primary"><?= lang('App.save') ?></button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="recordStandingModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content detail-ajax-form" method="post" action="<?= base_url('diocese/clergy-review/standing/' . (int) ($dioceseId ?? 0)) ?>"
              data-success-msg="<?= esc(lang('Clergy.standingSaved'), 'attr') ?>"
              data-fail-msg="<?= esc(lang('Clergy.standingSaveFailed'), 'attr') ?>">
            <div class="modal-header">
                <h5 class="modal-title"><?= lang('Clergy.modalRecordStandingTitle') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="person_id" value="<?= (int) ($clergy['person_id'] ?? 0) ?>">
                <div class="row g-2">
                    <div class="col-12">
                        <label class="form-label"><?= lang('Clergy.fieldStatusCode') ?> <span class="text-danger">*</span></label>
                        <select class="form-select form-select-sm" name="status_code" required>
                            <option value="resident"><?= lang('Clergy.standing.resident') ?></option>
                            <option value="licensed"><?= lang('Clergy.standing.licensed') ?></option>
                            <option value="transferred"><?= lang('Clergy.standing.transferred') ?></option>
                            <option value="retired"><?= lang('Clergy.standing.retired') ?></option>
                            <option value="suspended"><?= lang('Clergy.standing.suspended') ?></option>
                            <option value="inhibited"><?= lang('Clergy.standing.inhibited') ?></option>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label"><?= lang('Clergy.fieldEffectiveFrom') ?> <span class="text-danger">*</span></label>
                        <input type="date" class="form-control form-control-sm" name="effective_from" value="<?= esc(date('Y-m-d')) ?>" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label"><?= lang('Clergy.fieldEffectiveTo') ?></label>
                        <input type="date" class="form-control form-control-sm" name="effective_to">
                    </div>
                    <div class="col-12">
                        <label class="form-label"><?= lang('Clergy.fieldEvidenceReference') ?> <span class="text-danger">*</span></label>
                        <input type="text" class="form-control form-control-sm" name="evidence_reference" maxlength="255" required>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                <button type="submit" class="btn btn-outline-primary"><?= lang('App.save') ?></button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if (!empty($canonical['can_manage_appointments'])): ?>
<?php
$appointEligible = !empty($canonical['has_verified_ordination']) && ((int) ($canonical['positive_standing_count'] ?? 0) > 0);
?>
<div class="modal fade" id="appointOfficeModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="post" action="<?= base_url('leadership/store') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="user_id" value="<?= (int) $clergy['id'] ?>">
            <input type="hidden" name="role_category" value="clergy">
            <input type="hidden" name="active" value="1">
            <div class="modal-header">
                <h5 class="modal-title"><?= lang('Clergy.modalAppointOfficeTitle') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php if (!$appointEligible): ?>
                    <div class="alert alert-warning small" role="alert">
                        <?= esc(lang('Clergy.appointPrereqWarning')) ?>
                    </div>
                <?php endif; ?>
                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label"><?= lang('Leadership.scope') ?> <span class="text-danger">*</span></label>
                        <select class="form-select form-select-sm" name="scope_type" id="detailAppointScope" required>
                            <option value="parish"><?= lang('Clergy.scope.parish') ?></option>
                            <?php if (!empty($deaneries)): ?>
                                <option value="deanery"><?= lang('Clergy.scope.deanery') ?></option>
                            <?php endif; ?>
                            <option value="diocese"><?= lang('Clergy.scope.diocese') ?></option>
                        </select>
                    </div>
                    <div class="col-6" id="detailAppointParishWrap">
                        <label class="form-label"><?= lang('Clergy.colParish') ?> <span class="text-danger">*</span></label>
                        <select class="form-select form-select-sm" name="parish_id" id="detailAppointParish" required>
                            <option value=""><?= lang('Leadership.selectParish') ?></option>
                            <?php foreach (($parishes ?? []) as $parish): ?>
                                <option value="<?= (int) $parish['id'] ?>"><?= esc($parish['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php if (!empty($deaneries)): ?>
                    <div class="col-6 d-none" id="detailAppointDeaneryWrap">
                        <label class="form-label"><?= lang('Leadership.scopeDeanery') ?> <span class="text-danger">*</span></label>
                        <select class="form-select form-select-sm" name="deanery_id" id="detailAppointDeanery">
                            <option value=""><?= lang('Leadership.selectDeanery') ?></option>
                            <?php foreach ($deaneries as $deanery): ?>
                                <option value="<?= (int) $deanery['id'] ?>"><?= esc($deanery['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    <div class="col-6">
                        <label class="form-label"><?= lang('Leadership.roleCode') ?> <span class="text-danger">*</span></label>
                        <select class="form-select form-select-sm" name="role_code" id="detailAppointRoleCode" required>
                            <option value="rector" data-scope="parish" data-order="priest">rector</option>
                            <option value="priest_in_charge" data-scope="parish" data-order="priest">priest_in_charge</option>
                            <option value="interim_rector" data-scope="parish" data-order="priest">interim_rector</option>
                            <option value="vicar" data-scope="parish" data-order="priest">vicar</option>
                            <option value="cathedral_dean" data-scope="parish" data-order="priest">cathedral_dean</option>
                            <option value="regional_dean" data-scope="deanery" data-order="priest">regional_dean</option>
                            <option value="deanery_dean" data-scope="deanery" data-order="priest">deanery_dean</option>
                            <option value="coadjutor_bishop" data-scope="diocese" data-order="bishop">coadjutor_bishop</option>
                            <option value="suffragan_bishop" data-scope="diocese" data-order="bishop">suffragan_bishop</option>
                            <option value="assisting_bishop" data-scope="diocese" data-order="bishop">assisting_bishop</option>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label"><?= lang('Leadership.clergyOrder') ?> <span class="text-danger">*</span></label>
                        <select class="form-select form-select-sm" name="clergy_order" id="detailAppointOrder" required>
                            <option value="priest" selected><?= lang('Clergy.order.priest') ?></option>
                            <option value="deacon"><?= lang('Clergy.order.deacon') ?></option>
                            <option value="bishop"><?= lang('Clergy.order.bishop') ?></option>
                        </select>
                    </div>
                    <div class="col-8">
                        <label class="form-label"><?= lang('Leadership.title') ?> <span class="text-danger">*</span></label>
                        <input type="text" class="form-control form-control-sm" name="title" id="detailAppointTitle" value="Rector" required maxlength="150">
                    </div>
                    <div class="col-4">
                        <label class="form-label"><?= lang('Leadership.startDate') ?></label>
                        <input type="date" class="form-control form-control-sm" name="started_at" value="<?= esc(date('Y-m-d')) ?>">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                <button type="submit" class="btn btn-outline-primary" <?= !$appointEligible ? 'disabled' : '' ?>><?= lang('Leadership.savePosition') ?></button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="detailOfficeApproveModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content detail-ajax-form" method="post" action=""
              data-success-msg="<?= esc(lang('App.successUpdated'), 'attr') ?>"
              data-fail-msg="<?= esc(lang('Clergy.queueActionFailed'), 'attr') ?>">
            <div class="modal-header">
                <h5 class="modal-title"><?= lang('Clergy.modalOfficeApproveTitle') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="detail-approve-subject small text-muted mb-2"></p>
                <label class="form-label"><?= lang('Clergy.fieldEvidenceReference') ?> <span class="text-danger">*</span></label>
                <input type="text" class="form-control form-control-sm" name="evidence_reference" maxlength="255" required>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                <button type="submit" class="btn btn-outline-success"><?= lang('Clergy.actionApprove') ?></button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<?= $this->include('Diocese\\Views\\Clergy\\_verify_ordination_script') ?>

<script {csp-script-nonce}>
(function () {
    document.querySelectorAll('form.ordination-verification-form').forEach(function (form) {
        window.ekklesiaInitOrdinationVerificationForm(form);
    });

    document.querySelectorAll('.complete-ordination-date-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var modal = document.getElementById('completeOrdinationDateModal');
            if (!modal) { return; }
            var order = btn.dataset.orderCode || '';
            modal.querySelector('input[name="order_code"]').value = order;
            modal.querySelector('input[name="ordained_on"]').value = '';
            modal.querySelector('input[name="evidence_reference"]').value = '';
            var label = modal.querySelector('[data-complete-order-label]');
            if (label) { label.value = btn.dataset.orderLabel || order; }
        });
    });

    var positiveCount = <?= (int) ($canonical['positive_standing_count'] ?? 0) ?>;
    var modalEl = document.getElementById('liftStandingModal');
    var modal = new bootstrap.Modal(modalEl);
    var standingId = 0;
    document.querySelectorAll('.lift-standing-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            standingId = parseInt(btn.getAttribute('data-standing-id'), 10);
            var warning = document.getElementById('liftNoStandingWarning');
            if (warning) {
                warning.classList.toggle('d-none', positiveCount > 0);
            }
            modal.show();
        });
    });
    var warnDismiss = document.getElementById('liftWarningDismiss');
    if (warnDismiss) {
        warnDismiss.addEventListener('click', function () {
            document.getElementById('liftNoStandingWarning').classList.add('d-none');
        });
    }
    document.getElementById('liftStandingSubmit').addEventListener('click', function () {
        var csrfMeta = document.querySelector('meta[name="csrf-token"]');
        var csrfHeader = document.querySelector('meta[name="csrf-header"]')?.content ?? 'X-CSRF-TOKEN';
        var headers = {
            'X-Requested-With': 'XMLHttpRequest',
            'Content-Type': 'application/x-www-form-urlencoded',
        };
        if (csrfMeta) { headers[csrfHeader] = csrfMeta.content; }
        fetch('<?= base_url('diocese/clergy-review/standing') ?>/' + standingId + '/lift', {
            method: 'POST',
            credentials: 'same-origin',
            headers: headers,
            body: new URLSearchParams({
                lifted_on: document.getElementById('liftLiftedOn').value,
                evidence_reference: document.getElementById('liftEvidence').value,
            }).toString(),
        }).then(function (r) {
            var newToken = r.headers.get(csrfHeader);
            if (newToken && csrfMeta) { csrfMeta.content = newToken; }
            return r.json();
        }).then(function (res) {
            if (res && res.success) {
                var hasStanding = res.data && res.data.has_active_standing;
                if (!hasStanding) {
                    showAppToast('<?= esc(lang('Clergy.liftNoStandingWarning'), 'js') ?>', 'warning');
                } else if (document.getElementById('liftLiftedOn').value >= '<?= esc(date('Y-m-d'), 'js') ?>') {
                    showAppToast('<?= esc(lang('Clergy.liftEffectiveEndOfDay'), 'js') ?>', 'warning');
                } else {
                    showAppToast('<?= esc(lang('Clergy.liftSuccess'), 'js') ?>', 'success');
                }
                window.location.reload();
            } else {
                showAppToast('<?= esc(lang('Clergy.liftFailed'), 'js') ?>', 'danger');
            }
        }).catch(function () {
            showAppToast('<?= esc(lang('Clergy.liftFailed'), 'js') ?>', 'danger');
        });
    });

    document.querySelectorAll('form.detail-ajax-form').forEach(function (form) {
        form.dataset.allowRepeatSubmit = 'true';
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (typeof form.ekklesiaSyncOrdinationVerification === 'function') {
                form.ekklesiaSyncOrdinationVerification();
                var verificationSubmit = form.querySelector('button[type="submit"], input[type="submit"]');
                if (verificationSubmit && verificationSubmit.disabled) { return; }
            }
            if (form.dataset.inFlight === 'true') { return; }
            form.dataset.inFlight = 'true';
            var submitBtns = form.querySelectorAll('button[type="submit"]');
            submitBtns.forEach(function (b) { b.disabled = true; });
            var unlock = function () {
                form.dataset.inFlight = 'false';
                if (typeof form.ekklesiaSyncOrdinationVerification === 'function') {
                    form.ekklesiaSyncOrdinationVerification();
                } else {
                    submitBtns.forEach(function (b) { b.disabled = false; });
                }
            };
            var csrfMeta = document.querySelector('meta[name="csrf-token"]');
            var csrfHeader = document.querySelector('meta[name="csrf-header"]')?.content ?? 'X-CSRF-TOKEN';
            var headers = {
                'X-Requested-With': 'XMLHttpRequest',
                'Content-Type': 'application/x-www-form-urlencoded',
            };
            if (csrfMeta) { headers[csrfHeader] = csrfMeta.content; }
            fetch(form.action, {
                method: 'POST',
                credentials: 'same-origin',
                headers: headers,
                body: new URLSearchParams(new FormData(form)).toString(),
            }).then(function (r) {
                var newToken = r.headers.get(csrfHeader);
                if (newToken && csrfMeta) { csrfMeta.content = newToken; }
                return r.json().then(function (data) { return { ok: r.ok, data: data }; });
            }).then(function (res) {
                if (res.ok && res.data && res.data.success) {
                    if (typeof showAppToast === 'function') {
                        showAppToast(form.dataset.successMsg || '', 'success');
                    }
                    window.location.reload();
                } else {
                    unlock();
                    var msg = (res.data && res.data.message) || form.dataset.failMsg || '<?= esc(lang('Clergy.queueActionFailed'), 'js') ?>';
                    if (typeof showAppToast === 'function') { showAppToast(msg, 'danger'); } else { alert(msg); }
                }
            }).catch(function () {
                unlock();
                var msg = form.dataset.failMsg || '<?= esc(lang('Clergy.queueActionFailed'), 'js') ?>';
                if (typeof showAppToast === 'function') { showAppToast(msg, 'danger'); } else { alert(msg); }
            });
        });
    });

    var approveModalEl = document.getElementById('detailOfficeApproveModal');
    if (approveModalEl) {
        document.querySelectorAll('.detail-office-approve-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var form = approveModalEl.querySelector('form');
                form.action = btn.dataset.url || '';
                var subj = approveModalEl.querySelector('.detail-approve-subject');
                if (subj) { subj.textContent = btn.dataset.name || ''; }
                bootstrap.Modal.getOrCreateInstance(approveModalEl).show();
            });
        });
    }

    document.querySelectorAll('.detail-office-revoke-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (!confirm('<?= esc(lang('Clergy.confirmRevokeOffice'), 'js') ?>')) { return; }
            var csrfMeta = document.querySelector('meta[name="csrf-token"]');
            var csrfHeader = document.querySelector('meta[name="csrf-header"]')?.content ?? 'X-CSRF-TOKEN';
            var headers = { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded' };
            if (csrfMeta) { headers[csrfHeader] = csrfMeta.content; }
            fetch(btn.dataset.url || '', {
                method: 'POST',
                credentials: 'same-origin',
                headers: headers,
                body: '',
            }).then(function (r) {
                var newToken = r.headers.get(csrfHeader);
                if (newToken && csrfMeta) { csrfMeta.content = newToken; }
                return r.json().then(function (data) { return { ok: r.ok, data: data }; });
            }).then(function (res) {
                if (res.ok && res.data && res.data.success) {
                    window.location.reload();
                } else {
                    var msg = (res.data && res.data.message) || '<?= esc(lang('Clergy.queueActionFailed'), 'js') ?>';
                    if (typeof showAppToast === 'function') { showAppToast(msg, 'danger'); } else { alert(msg); }
                }
            }).catch(function () {
                if (typeof showAppToast === 'function') { showAppToast('<?= esc(lang('Clergy.queueActionFailed'), 'js') ?>', 'danger'); }
            });
        });
    });

    var appointScopeEl = document.getElementById('detailAppointScope');
    var appointParishWrap = document.getElementById('detailAppointParishWrap');
    var appointDeaneryWrap = document.getElementById('detailAppointDeaneryWrap');
    var appointParishEl = document.getElementById('detailAppointParish');
    var appointDeaneryEl = document.getElementById('detailAppointDeanery');
    var roleCodeEl = document.getElementById('detailAppointRoleCode');
    var orderEl = document.getElementById('detailAppointOrder');
    var titleEl = document.getElementById('detailAppointTitle');
    function syncDetailAppointRoleMeta() {
        if (!roleCodeEl || !orderEl) return;
        var opt = roleCodeEl.options[roleCodeEl.selectedIndex];
        if (opt && opt.dataset.order) {
            orderEl.value = opt.dataset.order;
        }
        if (titleEl && roleCodeEl.value) {
            titleEl.value = roleCodeEl.value.replace(/_/g, ' ').replace(/\b\w/g, function (c) { return c.toUpperCase(); });
        }
    }
    function syncDetailAppointScope() {
        if (!appointScopeEl) return;
        var val = appointScopeEl.value;
        if (appointParishWrap) { appointParishWrap.classList.toggle('d-none', val !== 'parish'); }
        if (appointParishEl) {
            appointParishEl.required = val === 'parish';
            if (val !== 'parish') { appointParishEl.value = ''; }
        }
        if (appointDeaneryWrap) { appointDeaneryWrap.classList.toggle('d-none', val !== 'deanery'); }
        if (appointDeaneryEl) {
            appointDeaneryEl.required = val === 'deanery';
            if (val !== 'deanery') { appointDeaneryEl.value = ''; }
        }
        if (roleCodeEl) {
            var firstEnabledIndex = -1;
            Array.prototype.forEach.call(roleCodeEl.options, function (opt, idx) {
                var matches = !opt.dataset.scope || opt.dataset.scope === val;
                opt.hidden = !matches;
                opt.disabled = !matches;
                if (matches && firstEnabledIndex === -1) {
                    firstEnabledIndex = idx;
                }
            });
            var cur = roleCodeEl.options[roleCodeEl.selectedIndex];
            if ((!cur || cur.disabled) && firstEnabledIndex !== -1) {
                roleCodeEl.selectedIndex = firstEnabledIndex;
            }
            syncDetailAppointRoleMeta();
        }
    }
    if (appointScopeEl) {
        appointScopeEl.addEventListener('change', syncDetailAppointScope);
        syncDetailAppointScope();
    }

    if (roleCodeEl && orderEl) {
        roleCodeEl.addEventListener('change', syncDetailAppointRoleMeta);
    }
})();
</script>
<?= $this->endSection() ?>
