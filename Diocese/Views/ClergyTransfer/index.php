<?= $this->extend('Diocese\Views\layouts/main') ?>

<?= $this->section('content') ?>

<?php
$filtersActive = ($filter_direction ?? 'all') !== 'all' || ($filter_status ?? '') !== '';
$authorityType = (string) ($authority['type'] ?? 'none');
$authorityColor = match ($authorityType) {
    'ordinary'           => 'success',
    'standing_committee' => 'warning',
    default              => 'danger',
};
$authorityLabel = match ($authorityType) {
    'ordinary'           => lang('Clergy.authorityOrdinary'),
    'standing_committee' => lang('Clergy.authorityStandingCommittee'),
    default              => lang('Clergy.authorityNone'),
};
?>

<div class="d-flex justify-content-start align-items-center flex-wrap gap-2 mb-3">
    <a href="<?= base_url('diocese/clergy') ?>" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1" aria-hidden="true"></i><?= lang('Clergy.backToClergy') ?>
    </a>
    <?php if (auth()->user()?->can('diocese.admin')): ?>
        <a href="<?= base_url('diocese/standing-committee') ?>" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-people me-1" aria-hidden="true"></i><?= lang('Clergy.navStandingCommittee') ?>
        </a>
    <?php endif; ?>
    <button class="btn btn-outline-secondary btn-sm" type="button" data-bs-toggle="collapse"
        data-bs-target="#transferFiltersCollapse" aria-expanded="<?= $filtersActive ? 'true' : 'false' ?>">
        <i class="bi bi-funnel me-1" aria-hidden="true"></i><?= lang('Services.apply') ?> / <?= lang('App.filter') ?>
    </button>
    <span class="badge border border-<?= $authorityColor ?> text-<?= $authorityColor ?> fw-normal ms-auto">
        <?= esc($authorityLabel) ?>
        <?php if ($authorityType === 'standing_committee'): ?>
            (<?= (int) ($authority['threshold'] ?? 0) ?> / <?= (int) ($authority['active_committee_count'] ?? 0) ?>)
        <?php endif; ?>
    </span>
</div>

<?php if ($authorityType === 'standing_committee'): ?>
    <div class="alert alert-warning mb-3" role="alert">
        <i class="bi bi-shield-exclamation me-1" aria-hidden="true"></i>
        <?= esc(lang('Clergy.transferVacancyBanner', [
            (int) ($authority['threshold'] ?? 0),
            (int) ($authority['active_committee_count'] ?? 0),
        ])) ?>
    </div>
<?php elseif ($authorityType === 'none'): ?>
    <div class="alert alert-danger mb-3" role="alert">
        <i class="bi bi-exclamation-octagon me-1" aria-hidden="true"></i>
        <?= ! empty($authority['blocked_by_other_bishop'])
            ? esc(lang('Clergy.transferBlockedByOtherBishop'))
            : esc(lang('Clergy.transferNoAuthorityBanner')) ?>
    </div>
<?php elseif (! $can_act_directly && $committee_seat === null): ?>
    <div class="alert alert-info mb-3" role="alert">
        <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
        <?= esc(lang('Clergy.transferReadOnlyBanner')) ?>
    </div>
<?php endif; ?>

<div class="collapse <?= $filtersActive ? 'show' : '' ?> mb-3" id="transferFiltersCollapse">
    <div class="card card-body filter-panel-body">
        <form method="get" action="<?= base_url('diocese/clergy-review/transfers/' . (int) $diocese_id) ?>" class="row g-2 align-items-end">
            <div class="col-md-4">
                <label for="filterDirection" class="form-label small mb-1"><?= lang('Clergy.transferDirectionLabel') ?></label>
                <select name="direction" id="filterDirection" class="form-select form-select-sm">
                    <option value="all" <?= $filter_direction === 'all' ? 'selected' : '' ?>><?= lang('Clergy.transferDirectionAll') ?></option>
                    <option value="outgoing" <?= $filter_direction === 'outgoing' ? 'selected' : '' ?>><?= lang('Clergy.transferDirectionOutgoing') ?></option>
                    <option value="incoming" <?= $filter_direction === 'incoming' ? 'selected' : '' ?>><?= lang('Clergy.transferDirectionIncoming') ?></option>
                </select>
            </div>
            <div class="col-md-4">
                <label for="filterStatus" class="form-label small mb-1"><?= lang('Clergy.colStatus') ?></label>
                <select name="status" id="filterStatus" class="form-select form-select-sm">
                    <option value="" <?= $filter_status === '' ? 'selected' : '' ?>><?= lang('App.all') ?></option>
                    <option value="open" <?= $filter_status === 'open' ? 'selected' : '' ?>><?= lang('Clergy.transferStatusOpen') ?></option>
                    <?php foreach (['requested', 'issued', 'on_hold', 'accepted', 'declined', 'refused', 'withdrawn', 'void'] as $st): ?>
                        <option value="<?= $st ?>" <?= $filter_status === $st ? 'selected' : '' ?>>
                            <?= esc(lang('Clergy.transferStatus.' . $st)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-primary flex-fill">
                    <i class="bi bi-funnel me-1" aria-hidden="true"></i><?= lang('Services.apply') ?>
                </button>
                <a href="<?= base_url('diocese/clergy-review/transfers/' . (int) $diocese_id) ?>" class="btn btn-sm btn-outline-secondary flex-fill">
                    <?= lang('App.clear') ?>
                </a>
            </div>
        </form>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-envelope-paper me-1" aria-hidden="true"></i><?= esc($diocese['name'] ?? '') ?> — <?= lang('Clergy.transfersTitle') ?></span>
        <span class="badge border border-secondary text-secondary fw-normal"><?= count($transfers) ?></span>
    </div>
    <div class="card-body p-0">
        <?php if ($transfers === []): ?>
            <div class="p-4 text-center text-muted">
                <i class="bi bi-inbox fs-3 d-block mb-2" aria-hidden="true"></i>
                <?= lang('Clergy.transfersEmpty') ?>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col"><?= lang('Clergy.transferClericLabel') ?></th>
                            <th scope="col"><?= lang('Clergy.transferDirectionLabel') ?></th>
                            <th scope="col"><?= lang('Clergy.transferRouteLabel') ?></th>
                            <th scope="col"><?= lang('Clergy.colStatus') ?></th>
                            <th scope="col"><?= lang('Clergy.transferDeadlinesLabel') ?></th>
                            <th scope="col" class="text-end"><?= lang('App.colActions') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($transfers as $t): ?>
                            <?php
                            $st = (string) ($t['status_code'] ?? 'requested');
                            $stColor = match ($st) {
                                'requested' => 'info',
                                'issued'    => 'primary',
                                'on_hold'   => 'warning',
                                'accepted'  => 'success',
                                'declined', 'refused', 'void' => 'danger',
                                default     => 'secondary',
                            };
                            $dirColor = ! empty($t['is_outgoing']) ? 'warning' : 'info';
                            $dirLabel = ! empty($t['is_outgoing']) ? lang('Clergy.transferDirectionOutgoing') : lang('Clergy.transferDirectionIncoming');
                            $isCommitteeOfficer = $committee_seat !== null && in_array((string) ($committee_seat['role_code'] ?? ''), ['standing_committee_president', 'standing_committee_secretary'], true);
                            $issueAtts = array_values(array_filter($t['attestations'] ?? [], static fn ($a) => ($a['action'] ?? '') === 'issue'));
                            $refuseAtts = array_values(array_filter($t['attestations'] ?? [], static fn ($a) => ($a['action'] ?? '') === 'refuse'));
                            $acceptAtts = array_values(array_filter($t['attestations'] ?? [], static fn ($a) => ($a['action'] ?? '') === 'accept'));
                            $declineAtts = array_values(array_filter($t['attestations'] ?? [], static fn ($a) => ($a['action'] ?? '') === 'decline'));
                            $resumeAtts = array_values(array_filter($t['attestations'] ?? [], static fn ($a) => ($a['action'] ?? '') === 'resume'));
                            $isOutgoing = ! empty($t['is_outgoing']);
                            $isIncoming = ! empty($t['is_incoming']);
                            $threshold = (int) ($authority['threshold'] ?? 0);
                            $resolveActThreshold = static function (array $atts, ?int $rowSnapshot) use ($threshold): int {
                                $snap = (int) ($atts[0]['committee_size_snapshot'] ?? $rowSnapshot ?? 0);
                                return $snap > 0 ? intdiv($snap, 2) + 1 : $threshold;
                            };
                            $issueThreshold = $resolveActThreshold($issueAtts, $t['issued_committee_size_snapshot'] ?? ($issueAtts !== [] ? ($t['committee_size_snapshot'] ?? null) : null));
                            $refuseThreshold = $resolveActThreshold($refuseAtts, null);
                            $acceptThreshold = $resolveActThreshold($acceptAtts, $t['accepted_committee_size_snapshot'] ?? ($acceptAtts !== [] ? ($t['committee_size_snapshot'] ?? null) : null));
                            $declineThreshold = $resolveActThreshold($declineAtts, null);
                            $resumeThreshold = $resolveActThreshold($resumeAtts, null);
                            ?>
                            <tr>
                                <td>
                                    <div class="fw-semibold"><?= esc($t['cleric_name'] ?? ('#' . (int) $t['person_id'])) ?></div>
                                    <small class="text-muted">
                                        <?= esc(lang('Clergy.order.' . (string) ($t['order_code'] ?? 'priest'))) ?>
                                        <?php if (! empty($t['called_to_cure'])): ?>
                                            · <span class="badge border border-primary text-primary fw-normal"><?= lang('Clergy.transferCalledToCureBadge') ?></span>
                                        <?php endif; ?>
                                    </small>
                                </td>
                                <td>
                                    <span class="badge border border-<?= $dirColor ?> text-<?= $dirColor ?> fw-normal"><?= esc($dirLabel) ?></span>
                                </td>
                                <td>
                                    <div class="small">
                                        <?= esc($t['from_diocese_name'] ?? ('#' . (int) $t['from_diocese_id'])) ?>
                                        <i class="bi bi-arrow-right mx-1" aria-hidden="true"></i>
                                        <?= esc($t['to_diocese_name'] ?? ('#' . (int) $t['to_diocese_id'])) ?>
                                    </div>
                                    <?php if (! empty($t['to_parish_name'])): ?>
                                        <small class="text-muted"><i class="bi bi-building me-1" aria-hidden="true"></i><?= esc($t['to_parish_name']) ?></small>
                                    <?php endif; ?>
                                    <?php if (! empty($t['intent_acknowledged_at'])): ?>
                                        <div><span class="badge border border-success text-success fw-normal"><?= lang('Clergy.transferIntentAcknowledgedBadge') ?></span></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge border border-<?= $stColor ?> text-<?= $stColor ?> fw-normal">
                                        <?= esc(lang('Clergy.transferStatus.' . $st)) ?>
                                    </span>
                                    <?php if ($st === 'requested' && $issueAtts !== []): ?>
                                        <div class="small text-muted mt-1">
                                            <?= esc(lang('Clergy.transferActionIssue')) ?>: <?= esc(lang('Clergy.transferAttestationProgress', [count($issueAtts), $issueThreshold])) ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($st === 'requested' && $refuseAtts !== []): ?>
                                        <div class="small text-muted mt-1">
                                            <?= esc(lang('Clergy.transferActionRefuse')) ?>: <?= esc(lang('Clergy.transferAttestationProgress', [count($refuseAtts), $refuseThreshold])) ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($st === 'issued' && $acceptAtts !== []): ?>
                                        <div class="small text-muted mt-1">
                                            <?= esc(lang('Clergy.transferActionAccept')) ?>: <?= esc(lang('Clergy.transferAttestationProgress', [count($acceptAtts), $acceptThreshold])) ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (in_array($st, ['issued', 'on_hold'], true) && $declineAtts !== []): ?>
                                        <div class="small text-muted mt-1">
                                            <?= esc(lang('Clergy.transferActionDecline')) ?>: <?= esc(lang('Clergy.transferAttestationProgress', [count($declineAtts), $declineThreshold])) ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($st === 'on_hold' && $resumeAtts !== []): ?>
                                        <div class="small text-muted mt-1">
                                            <?= esc(lang('Clergy.transferActionResumeHold')) ?>: <?= esc(lang('Clergy.transferAttestationProgress', [count($resumeAtts), $resumeThreshold])) ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (! empty($t['decision_reason_code'])): ?>
                                        <div class="small text-muted"><?= esc((string) $t['decision_reason_code']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="small">
                                    <?php if (! empty($t['issued_on'])): ?>
                                        <div><?= lang('Clergy.transferIssuedOn') ?>: <?= esc((string) $t['issued_on']) ?></div>
                                    <?php endif; ?>
                                    <?php if (! empty($t['valid_until'])): ?>
                                        <div><?= lang('Clergy.transferValidUntil') ?>: <?= esc((string) $t['valid_until']) ?></div>
                                    <?php endif; ?>
                                    <?php if (! empty($t['received_on'])): ?>
                                        <div><?= lang('Clergy.transferReceivedOnLabel') ?>: <?= esc((string) $t['received_on']) ?></div>
                                    <?php endif; ?>
                                    <?php if (! empty($t['accept_by']) && in_array($st, ['issued', 'on_hold'], true)): ?>
                                        <div class="text-warning"><?= lang('Clergy.transferAcceptBy') ?>: <?= esc((string) $t['accept_by']) ?></div>
                                    <?php endif; ?>
                                    <?php if (! empty($t['accepted_on'])): ?>
                                        <div class="text-success"><?= lang('Clergy.transferAcceptedOn') ?>: <?= esc((string) $t['accepted_on']) ?></div>
                                    <?php endif; ?>
                                    <?php if ($st === 'accepted'): ?>
                                        <?php if (! empty($t['certificate_issued_on'])): ?>
                                            <div class="text-success"><?= lang('Clergy.transferCertificateIssuedOn') ?>: <?= esc((string) $t['certificate_issued_on']) ?></div>
                                        <?php else: ?>
                                            <div><span class="badge border border-warning text-warning fw-normal"><?= lang('Clergy.transferCertificatePendingBadge') ?></span></div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <div class="dropdown">
                                        <button class="btn btn-outline-secondary btn-sm" type="button" data-bs-toggle="dropdown"
                                            aria-expanded="false" title="<?= esc(lang('App.colActions')) ?>">
                                            <i class="bi bi-three-dots-vertical" aria-hidden="true"></i>
                                        </button>
                                        <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                            <?php if ($isOutgoing && $st === 'requested' && $can_act_directly): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-open-issue"
                                                        data-transfer-id="<?= (int) $t['id'] ?>"
                                                        data-cleric-name="<?= esc((string) ($t['cleric_name'] ?? ''), 'attr') ?>"
                                                        data-route="<?= esc((string) ($t['from_diocese_name'] ?? '') . ' -> ' . (string) ($t['to_diocese_name'] ?? ''), 'attr') ?>"
                                                        data-discipline="<?= esc(json_encode($t['recent_discipline'] ?? []), 'attr') ?>">
                                                        <i class="bi bi-file-earmark-check me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionIssue') ?>
                                                    </button>
                                                </li>
                                                <li><hr class="dropdown-divider"></li>
                                                <li>
                                                    <button type="button" class="dropdown-item text-danger js-open-refuse"
                                                        data-transfer-id="<?= (int) $t['id'] ?>"
                                                        data-cleric-name="<?= esc((string) ($t['cleric_name'] ?? ''), 'attr') ?>">
                                                        <i class="bi bi-x-circle me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionRefuse') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isOutgoing && $st === 'requested' && $committee_seat !== null): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-open-attest"
                                                        data-transfer-id="<?= (int) $t['id'] ?>"
                                                        data-action="issue"
                                                        data-cleric-name="<?= esc((string) ($t['cleric_name'] ?? ''), 'attr') ?>"
                                                        data-count="<?= count($issueAtts) ?>"
                                                        data-threshold="<?= $issueThreshold ?>"
                                                        data-meeting-date="<?= esc((string) ($issueAtts[0]['meeting_date'] ?? ''), 'attr') ?>"
                                                        data-minutes-ref="<?= esc((string) ($issueAtts[0]['minutes_reference'] ?? ''), 'attr') ?>"
                                                        data-pension-ref="<?= esc((string) ($t['pension_statement_reference'] ?? ''), 'attr') ?>">
                                                        <i class="bi bi-pen me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionAttestIssue') ?>
                                                    </button>
                                                </li>
                                                <li><hr class="dropdown-divider"></li>
                                                <li>
                                                    <button type="button" class="dropdown-item text-danger js-open-attest"
                                                        data-transfer-id="<?= (int) $t['id'] ?>"
                                                        data-action="refuse"
                                                        data-cleric-name="<?= esc((string) ($t['cleric_name'] ?? ''), 'attr') ?>"
                                                        data-count="<?= count($refuseAtts) ?>"
                                                        data-threshold="<?= $refuseThreshold ?>"
                                                        data-meeting-date="<?= esc((string) ($refuseAtts[0]['meeting_date'] ?? ''), 'attr') ?>"
                                                        data-minutes-ref="<?= esc((string) ($refuseAtts[0]['minutes_reference'] ?? ''), 'attr') ?>">
                                                        <i class="bi bi-x-circle me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionAttestRefuse') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isIncoming && $st === 'requested' && ($can_act_directly || $committee_seat !== null) && empty($t['intent_acknowledged_at'])): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-ack-intent"
                                                        data-transfer-id="<?= (int) $t['id'] ?>">
                                                        <i class="bi bi-hand-thumbs-up me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionAckIntent') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isIncoming && $st === 'issued' && ($can_act_directly || $committee_seat !== null) && empty($t['received_on'])): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-open-receive"
                                                        data-transfer-id="<?= (int) $t['id'] ?>"
                                                        data-issued-on="<?= esc((string) ($t['issued_on'] ?? ''), 'attr') ?>"
                                                        data-valid-until="<?= esc((string) ($t['valid_until'] ?? ''), 'attr') ?>">
                                                        <i class="bi bi-calendar-check me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionMarkReceived') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isIncoming && $st === 'issued' && $can_act_directly): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-open-accept"
                                                        data-transfer-id="<?= (int) $t['id'] ?>"
                                                        data-cleric-name="<?= esc((string) ($t['cleric_name'] ?? ''), 'attr') ?>"
                                                        data-route="<?= esc((string) ($t['from_diocese_name'] ?? '') . ' -> ' . (string) ($t['to_diocese_name'] ?? ''), 'attr') ?>"
                                                        data-received-on="<?= esc((string) ($t['received_on'] ?? ''), 'attr') ?>"
                                                        data-consequences="<?= esc(json_encode($t['sending_consequences'] ?? []), 'attr') ?>">
                                                        <i class="bi bi-patch-check me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionAccept') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isIncoming && $st === 'issued' && $committee_seat !== null): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-open-attest"
                                                        data-transfer-id="<?= (int) $t['id'] ?>"
                                                        data-action="accept"
                                                        data-cleric-name="<?= esc((string) ($t['cleric_name'] ?? ''), 'attr') ?>"
                                                        data-count="<?= count($acceptAtts) ?>"
                                                        data-threshold="<?= $acceptThreshold ?>"
                                                        data-meeting-date="<?= esc((string) ($acceptAtts[0]['meeting_date'] ?? ''), 'attr') ?>"
                                                        data-minutes-ref="<?= esc((string) ($acceptAtts[0]['minutes_reference'] ?? ''), 'attr') ?>"
                                                        data-received-on="<?= esc((string) ($t['received_on'] ?? ''), 'attr') ?>">
                                                        <i class="bi bi-pen me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionAttestAccept') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isIncoming && $st === 'issued' && ! empty($t['received_on']) && ($can_act_directly || $isCommitteeOfficer)): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item text-warning js-open-hold"
                                                        data-transfer-id="<?= (int) $t['id'] ?>">
                                                        <i class="bi bi-pause-circle me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionPlaceHold') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isIncoming && $st === 'on_hold' && $can_act_directly): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-open-resume"
                                                        data-transfer-id="<?= (int) $t['id'] ?>">
                                                        <i class="bi bi-play-circle me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionResumeHold') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isIncoming && $st === 'on_hold' && $committee_seat !== null): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-open-attest"
                                                        data-transfer-id="<?= (int) $t['id'] ?>"
                                                        data-action="resume"
                                                        data-cleric-name="<?= esc((string) ($t['cleric_name'] ?? ''), 'attr') ?>"
                                                        data-count="<?= count($resumeAtts) ?>"
                                                        data-threshold="<?= $resumeThreshold ?>"
                                                        data-meeting-date="<?= esc((string) ($resumeAtts[0]['meeting_date'] ?? ''), 'attr') ?>"
                                                        data-minutes-ref="<?= esc((string) ($resumeAtts[0]['minutes_reference'] ?? ''), 'attr') ?>">
                                                        <i class="bi bi-play-circle me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionAttestResume') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isIncoming && in_array($st, ['issued', 'on_hold'], true) && $can_act_directly): ?>
                                                <li><hr class="dropdown-divider"></li>
                                                <li>
                                                    <button type="button" class="dropdown-item text-danger js-open-decline"
                                                        data-transfer-id="<?= (int) $t['id'] ?>"
                                                        data-called-to-cure="<?= ! empty($t['called_to_cure']) ? '1' : '0' ?>">
                                                        <i class="bi bi-slash-circle me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionDecline') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isIncoming && in_array($st, ['issued', 'on_hold'], true) && $committee_seat !== null): ?>
                                                <li><hr class="dropdown-divider"></li>
                                                <li>
                                                    <button type="button" class="dropdown-item text-danger js-open-attest"
                                                        data-transfer-id="<?= (int) $t['id'] ?>"
                                                        data-action="decline"
                                                        data-called-to-cure="<?= ! empty($t['called_to_cure']) ? '1' : '0' ?>"
                                                        data-cleric-name="<?= esc((string) ($t['cleric_name'] ?? ''), 'attr') ?>"
                                                        data-count="<?= count($declineAtts) ?>"
                                                        data-threshold="<?= $declineThreshold ?>"
                                                        data-meeting-date="<?= esc((string) ($declineAtts[0]['meeting_date'] ?? ''), 'attr') ?>"
                                                        data-minutes-ref="<?= esc((string) ($declineAtts[0]['minutes_reference'] ?? ''), 'attr') ?>">
                                                        <i class="bi bi-slash-circle me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionAttestDecline') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isIncoming && $st === 'accepted' && empty($t['certificate_issued_on']) && ($can_act_directly || $isCommitteeOfficer)): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item text-success js-open-certificate"
                                                        data-transfer-id="<?= (int) $t['id'] ?>"
                                                        data-cleric-name="<?= esc((string) ($t['cleric_name'] ?? ''), 'attr') ?>"
                                                        data-accepted-on="<?= esc((string) ($t['accepted_on'] ?? ''), 'attr') ?>">
                                                        <i class="bi bi-award me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionIssueCertificate') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if (! empty($t['letters_text']) || ! empty($t['certificate_text'])): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-view-canonical-doc"
                                                        data-letters="<?= esc((string) ($t['letters_text'] ?? ''), 'attr') ?>"
                                                        data-certificate="<?= esc((string) ($t['certificate_text'] ?? ''), 'attr') ?>">
                                                        <i class="bi bi-journal-text me-2" aria-hidden="true"></i><?= lang('Clergy.transferViewCanonicalText') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>
                                        </ul>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('modals') ?>
<?= view('Diocese\Views\ClergyTransfer/_issue_modal') ?>
<?= view('Diocese\Views\ClergyTransfer/_accept_modal') ?>
<?= view('Diocese\Views\ClergyTransfer/_attest_panel') ?>

<div class="modal fade" id="receiveLettersModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="receiveLettersForm">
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

<div class="modal fade" id="decisionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="decisionForm">
                <div class="modal-header">
                    <h5 class="modal-title" id="decisionModalTitle"></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= esc(lang('App.close')) ?>"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="decisionUrl">
                    <div class="mb-3 d-none" id="decisionReasonGroup">
                        <label for="decisionReasonSelect" class="form-label"><?= lang('Clergy.transferReasonLabel') ?> <span class="text-danger">*</span></label>
                        <select class="form-select" id="decisionReasonSelect" name="reason_code"></select>
                    </div>
                    <div class="mb-3">
                        <label for="decisionEvidenceInput" class="form-label"><?= lang('Clergy.fieldEvidenceReference') ?> <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="decisionEvidenceInput" name="evidence_reference" maxlength="255" required>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                    <button type="submit" class="btn btn-outline-danger" id="decisionSubmitBtn"><?= lang('App.confirm') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="issueCertificateModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="issueCertificateForm">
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

<div class="modal fade" id="canonicalDocModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><?= lang('Clergy.transferViewCanonicalText') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= esc(lang('App.close')) ?>"></button>
            </div>
            <div class="modal-body">
                <div id="canonicalLettersBlock" class="mb-3 d-none">
                    <h6><?= lang('Clergy.transferLettersHeading') ?></h6>
                    <blockquote class="blockquote small border-start border-3 ps-3" id="canonicalLettersText"></blockquote>
                </div>
                <div id="canonicalCertBlock" class="d-none">
                    <h6><?= lang('Clergy.transferCertificateHeading') ?></h6>
                    <blockquote class="blockquote small border-start border-3 border-success ps-3" id="canonicalCertText"></blockquote>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.close') ?></button>
            </div>
        </div>
    </div>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script {csp-script-nonce}>
(function () {
    const baseUrl = <?= json_encode(rtrim(base_url('diocese/clergy-review/transfers'), '/')) ?>;
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    const csrfHeader = document.querySelector('meta[name="csrf-header"]')?.content ?? 'X-CSRF-TOKEN';
    const refuseReasons = <?= json_encode($refuse_reasons) ?>;
    const declineReasons = <?= json_encode($decline_reasons) ?>;
    const errFallback = <?= json_encode(lang('Clergy.transferActionFailed')) ?>;

    function postForm(url, params) {
        const headers = {
            'X-Requested-With': 'XMLHttpRequest',
            'Content-Type': 'application/x-www-form-urlencoded',
        };
        if (csrfMeta) {
            headers[csrfHeader] = csrfMeta.content;
        }
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: headers,
            body: new URLSearchParams(params).toString(),
        }).then(function (r) {
            const newToken = r.headers.get(csrfHeader);
            if (newToken && csrfMeta) {
                csrfMeta.content = newToken;
            }
            return r.json();
        });
    }

    function notifyResult(data) {
        if (data && data.success) {
            if (typeof showAppToast === 'function') {
                showAppToast(data.message || 'Saved', 'success');
            }
            window.location.reload();
        } else {
            const msg = (data && data.message) ? data.message : errFallback;
            if (typeof showAppToast === 'function') {
                showAppToast(msg, 'danger');
            } else {
                alert(msg);
            }
        }
    }

    document.querySelectorAll('.js-open-issue').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('issueTransferId').value = btn.dataset.transferId;
            document.getElementById('issueClericName').textContent = btn.dataset.clericName || '';
            document.getElementById('issueRouteSummary').textContent = btn.dataset.route || '';
            document.getElementById('issueLettersEvidence').value = '';
            document.getElementById('issuePensionStatementRef').value = '';
            document.getElementById('issueGoodStandingCert').checked = false;

            const hist = JSON.parse(btn.dataset.discipline || '[]');
            const box = document.getElementById('issueDisciplineWarning');
            const list = document.getElementById('issueDisciplineList');
            list.innerHTML = '';
            if (hist.length > 0) {
                hist.forEach(function (item) {
                    const li = document.createElement('li');
                    li.textContent = (item.status_code || '') + ' (' + (item.effective_from || '') + ' - ' + (item.effective_to || 'present') + ')';
                    list.appendChild(li);
                });
                box.classList.remove('d-none');
            } else {
                box.classList.add('d-none');
            }
            new bootstrap.Modal(document.getElementById('issueLettersModal')).show();
        });
    });

    document.getElementById('issueLettersForm')?.addEventListener('submit', function (e) {
        e.preventDefault();
        const id = document.getElementById('issueTransferId').value;
        postForm(baseUrl + '/issue/' + id, {
            letters_evidence_reference: document.getElementById('issueLettersEvidence').value,
            pension_statement_reference: document.getElementById('issuePensionStatementRef').value,
            good_standing_certified: document.getElementById('issueGoodStandingCert').checked ? '1' : '0',
        }).then(notifyResult).catch(function () { notifyResult(null); });
    });

    document.querySelectorAll('.js-open-accept').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('acceptTransferId').value = btn.dataset.transferId;
            document.getElementById('acceptClericName').textContent = btn.dataset.clericName || '';
            document.getElementById('acceptRouteSummary').textContent = btn.dataset.route || '';
            document.getElementById('acceptReceivedOn').value = btn.dataset.receivedOn || '';
            document.getElementById('acceptEvidenceRef').value = '';
            document.getElementById('acceptPriorRefusalCleared').checked = false;

            const cons = JSON.parse(btn.dataset.consequences || '{}');
            const cBox = document.getElementById('acceptConsequencesBox');
            const cList = document.getElementById('acceptConsequencesList');
            cList.innerHTML = '';
            (cons.clergy_offices || []).forEach(function (o) {
                const li = document.createElement('li');
                li.textContent = (o.title || o.role_code) + (o.parish_name ? ' — ' + o.parish_name : '');
                cList.appendChild(li);
            });
            (cons.committee_seats || []).forEach(function (s) {
                const li = document.createElement('li');
                li.textContent = s.title || s.role_code;
                cList.appendChild(li);
            });
            cBox.classList.toggle('d-none', cList.children.length === 0);

            const sBox = document.getElementById('acceptStaffWarningBox');
            const sText = document.getElementById('acceptStaffWarningText');
            if ((cons.parish_staff_roles || []).length > 0) {
                sText.textContent = cons.parish_staff_roles.map(function (r) { return r.parish_name; }).join(', ');
                sBox.classList.remove('d-none');
            } else {
                sBox.classList.add('d-none');
            }

            new bootstrap.Modal(document.getElementById('acceptLettersModal')).show();
        });
    });

    document.getElementById('acceptLettersForm')?.addEventListener('submit', function (e) {
        e.preventDefault();
        const id = document.getElementById('acceptTransferId').value;
        postForm(baseUrl + '/accept/' + id, {
            acceptance_evidence_reference: document.getElementById('acceptEvidenceRef').value,
            received_on: document.getElementById('acceptReceivedOn').value,
            prior_refusal_cleared: document.getElementById('acceptPriorRefusalCleared').checked ? '1' : '0',
        }).then(notifyResult).catch(function () { notifyResult(null); });
    });

    document.querySelectorAll('.js-open-attest').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const action = btn.dataset.action;
            document.getElementById('attestTransferId').value = btn.dataset.transferId;
            document.getElementById('attestAction').value = action;
            document.getElementById('attestClericName').textContent = btn.dataset.clericName || '';
            document.getElementById('attestProgressBadge').textContent = (btn.dataset.count || '0') + ' / ' + (btn.dataset.threshold || '0');
            document.getElementById('attestMeetingDate').value = btn.dataset.meetingDate || '';
            document.getElementById('attestMinutesRef').value = btn.dataset.minutesRef || '';
            document.getElementById('attestEvidenceRef').value = '';
            document.getElementById('attestPensionRef').value = btn.dataset.pensionRef || '';
            document.getElementById('attestReceivedOn').value = btn.dataset.receivedOn || '';
            document.getElementById('attestIssueFields').classList.toggle('d-none', action !== 'issue');
            document.getElementById('attestAcceptFields').classList.toggle('d-none', action !== 'accept');

            const reasonGroup = document.getElementById('attestReasonGroup');
            const reasonSel = document.getElementById('attestReasonSelect');
            reasonSel.innerHTML = '';
            let reasons = [];
            if (action === 'refuse') {
                reasons = refuseReasons;
            } else if (action === 'decline') {
                const called = btn.dataset.calledToCure === '1';
                reasons = called ? declineReasons.filter(function (r) { return r !== 'no_ministry_need'; }) : declineReasons;
            }
            if (reasons.length > 0) {
                reasons.forEach(function (r) {
                    const opt = document.createElement('option');
                    opt.value = r;
                    opt.textContent = r.replace(/_/g, ' ');
                    reasonSel.appendChild(opt);
                });
                reasonGroup.classList.remove('d-none');
                reasonSel.required = true;
            } else {
                reasonGroup.classList.add('d-none');
                reasonSel.required = false;
            }

            new bootstrap.Modal(document.getElementById('attestTransferModal')).show();
        });
    });

    document.getElementById('attestTransferForm')?.addEventListener('submit', function (e) {
        e.preventDefault();
        const id = document.getElementById('attestTransferId').value;
        const payload = {
            action: document.getElementById('attestAction').value,
            meeting_date: document.getElementById('attestMeetingDate').value,
            minutes_reference: document.getElementById('attestMinutesRef').value,
            evidence_reference: document.getElementById('attestEvidenceRef').value,
            pension_statement_reference: document.getElementById('attestPensionRef').value,
            good_standing_certified: document.getElementById('attestGoodStandingCert').checked ? '1' : '0',
            prior_refusal_cleared: document.getElementById('attestPriorRefusalCleared').checked ? '1' : '0',
            received_on: document.getElementById('attestReceivedOn').value,
        };
        if (!document.getElementById('attestReasonGroup').classList.contains('d-none')) {
            payload.reason_code = document.getElementById('attestReasonSelect').value;
        }
        postForm(baseUrl + '/attest/' + id, payload).then(notifyResult).catch(function () { notifyResult(null); });
    });

    document.querySelectorAll('.js-open-certificate').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('certificateTransferId').value = btn.dataset.transferId;
            document.getElementById('certificateClericName').textContent = btn.dataset.clericName || '';
            const dateInput = document.getElementById('certificateIssuedOnInput');
            dateInput.min = btn.dataset.acceptedOn || '';
            dateInput.value = '<?= date('Y-m-d') ?>';
            new bootstrap.Modal(document.getElementById('issueCertificateModal')).show();
        });
    });

    document.getElementById('issueCertificateForm')?.addEventListener('submit', function (e) {
        e.preventDefault();
        const id = document.getElementById('certificateTransferId').value;
        postForm(baseUrl + '/issue-certificate/' + id, {
            certificate_issued_on: document.getElementById('certificateIssuedOnInput').value,
        }).then(notifyResult).catch(function () { notifyResult(null); });
    });

    document.querySelectorAll('.js-ack-intent').forEach(function (btn) {
        btn.addEventListener('click', function () {
            postForm(baseUrl + '/acknowledge-intent/' + btn.dataset.transferId, {})
                .then(notifyResult).catch(function () { notifyResult(null); });
        });
    });

    document.querySelectorAll('.js-open-receive').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('receiveTransferId').value = btn.dataset.transferId;
            new bootstrap.Modal(document.getElementById('receiveLettersModal')).show();
        });
    });

    document.getElementById('receiveLettersForm')?.addEventListener('submit', function (e) {
        e.preventDefault();
        const id = document.getElementById('receiveTransferId').value;
        postForm(baseUrl + '/receive/' + id, {
            received_on: document.getElementById('receiveDateInput').value,
        }).then(notifyResult).catch(function () { notifyResult(null); });
    });

    function openDecisionModal(title, url, reasons) {
        document.getElementById('decisionModalTitle').textContent = title;
        document.getElementById('decisionUrl').value = url;
        document.getElementById('decisionEvidenceInput').value = '';
        const group = document.getElementById('decisionReasonGroup');
        const sel = document.getElementById('decisionReasonSelect');
        sel.innerHTML = '';
        if (reasons && reasons.length > 0) {
            reasons.forEach(function (r) {
                const opt = document.createElement('option');
                opt.value = r;
                opt.textContent = r.replace(/_/g, ' ');
                sel.appendChild(opt);
            });
            group.classList.remove('d-none');
            sel.required = true;
        } else {
            group.classList.add('d-none');
            sel.required = false;
        }
        new bootstrap.Modal(document.getElementById('decisionModal')).show();
    }

    document.querySelectorAll('.js-open-refuse').forEach(function (btn) {
        btn.addEventListener('click', function () {
            openDecisionModal(<?= json_encode(lang('Clergy.transferActionRefuse')) ?>, baseUrl + '/refuse/' + btn.dataset.transferId, refuseReasons);
        });
    });

    document.querySelectorAll('.js-open-decline').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const called = btn.dataset.calledToCure === '1';
            const allowed = called ? declineReasons.filter(function (r) { return r !== 'no_ministry_need'; }) : declineReasons;
            openDecisionModal(<?= json_encode(lang('Clergy.transferActionDecline')) ?>, baseUrl + '/decline/' + btn.dataset.transferId, allowed);
        });
    });

    document.querySelectorAll('.js-open-hold').forEach(function (btn) {
        btn.addEventListener('click', function () {
            openDecisionModal(<?= json_encode(lang('Clergy.transferActionPlaceHold')) ?>, baseUrl + '/hold/' + btn.dataset.transferId, []);
        });
    });

    document.querySelectorAll('.js-open-resume').forEach(function (btn) {
        btn.addEventListener('click', function () {
            openDecisionModal(<?= json_encode(lang('Clergy.transferActionResumeHold')) ?>, baseUrl + '/resume/' + btn.dataset.transferId, []);
        });
    });

    document.getElementById('decisionForm')?.addEventListener('submit', function (e) {
        e.preventDefault();
        const payload = { evidence_reference: document.getElementById('decisionEvidenceInput').value };
        const sel = document.getElementById('decisionReasonSelect');
        if (!document.getElementById('decisionReasonGroup').classList.contains('d-none')) {
            payload.reason_code = sel.value;
        }
        postForm(document.getElementById('decisionUrl').value, payload)
            .then(notifyResult).catch(function () { notifyResult(null); });
    });

    document.querySelectorAll('.js-view-canonical-doc').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const letters = btn.dataset.letters || '';
            const cert = btn.dataset.certificate || '';
            document.getElementById('canonicalLettersBlock').classList.toggle('d-none', letters === '');
            document.getElementById('canonicalLettersText').textContent = letters;
            document.getElementById('canonicalCertBlock').classList.toggle('d-none', cert === '');
            document.getElementById('canonicalCertText').textContent = cert;
            new bootstrap.Modal(document.getElementById('canonicalDocModal')).show();
        });
    });
}());
</script>
<?= $this->endSection() ?>
