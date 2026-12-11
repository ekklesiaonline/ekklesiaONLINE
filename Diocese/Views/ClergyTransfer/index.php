<?= $this->extend('Diocese\Views\layouts/main') ?>

<?= $this->section('content') ?>

<?php
$filterDirection = (string) ($filter_direction ?? 'all');
$filterStatus = (string) ($filter_status ?? '');
$filterQ = (string) ($filter_q ?? '');
$filtersActive = $filterDirection !== 'all' || $filterStatus !== '' || $filterQ !== '';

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

$queueSummary = $summary ?? [
    'outgoing_requested'         => 0,
    'outgoing_issued'            => 0,
    'incoming_awaiting_receipt'  => 0,
    'incoming_awaiting_decision' => 0,
    'expiring_soon'              => 0,
];
$pageInfo = $pagination ?? [
    'total'       => count($transfers),
    'page'        => 1,
    'per_page'    => 10,
    'total_pages' => 1,
];
$currentPage = (int) ($pageInfo['page'] ?? 1);
$perPage = (int) ($pageInfo['per_page'] ?? 10);
$totalPages = max(1, (int) ($pageInfo['total_pages'] ?? 1));
$totalRows = (int) ($pageInfo['total'] ?? count($transfers));
$queueBasePath = 'diocese/clergy-transfers/diocese/' . (int) $diocese_id;
$currentUserId = (int) (auth()->id() ?? 0);

$buildQueueUrl = static function (array $overrides = []) use ($queueBasePath, $filterDirection, $filterStatus, $filterQ, $perPage): string {
    $params = [
        'direction' => $filterDirection,
        'status'    => $filterStatus,
        'q'         => $filterQ,
        'per_page'  => $perPage,
    ];
    foreach ($overrides as $k => $v) {
        $params[$k] = $v;
    }
    $clean = [];
    if (($params['direction'] ?? 'all') !== 'all') {
        $clean['direction'] = $params['direction'];
    }
    if (($params['status'] ?? '') !== '') {
        $clean['status'] = $params['status'];
    }
    if (($params['q'] ?? '') !== '') {
        $clean['q'] = $params['q'];
    }
    if ((int) ($params['per_page'] ?? 10) !== 10) {
        $clean['per_page'] = (int) $params['per_page'];
    }
    if ((int) ($params['page'] ?? 1) > 1) {
        $clean['page'] = (int) $params['page'];
    }

    $qs = http_build_query($clean);
    return base_url($queueBasePath) . ($qs !== '' ? '?' . $qs : '');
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
    <?php if (! empty($can_process)): ?>
        <button type="button" class="btn btn-outline-primary btn-sm" id="btnOpenInitiateTransfer">
            <i class="bi bi-envelope-plus me-1" aria-hidden="true"></i><?= lang('Clergy.transferInitiateAction') ?>
        </button>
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
<?php elseif (! $can_act_directly && $committee_seat === null && empty($can_process)): ?>
    <div class="alert alert-info mb-3" role="alert">
        <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
        <?= esc(lang('Clergy.transferReadOnlyBanner')) ?>
    </div>
<?php endif; ?>

<div class="row row-cols-2 row-cols-md-5 g-3 mb-3">
    <div class="col">
        <a href="<?= esc($buildQueueUrl(['direction' => 'outgoing', 'status' => 'requested', 'page' => 1]), 'attr') ?>" class="text-decoration-none">
            <div class="card h-100">
                <div class="card-body py-2 px-3">
                    <div class="small text-muted"><?= lang('Clergy.transferKpiOutgoingRequested') ?></div>
                    <div class="fs-4 fw-semibold text-info"><?= (int) ($queueSummary['outgoing_requested'] ?? 0) ?></div>
                </div>
            </div>
        </a>
    </div>
    <div class="col">
        <a href="<?= esc($buildQueueUrl(['direction' => 'outgoing', 'status' => 'issued', 'page' => 1]), 'attr') ?>" class="text-decoration-none">
            <div class="card h-100">
                <div class="card-body py-2 px-3">
                    <div class="small text-muted"><?= lang('Clergy.transferKpiOutgoingIssued') ?></div>
                    <div class="fs-4 fw-semibold text-primary"><?= (int) ($queueSummary['outgoing_issued'] ?? 0) ?></div>
                </div>
            </div>
        </a>
    </div>
    <div class="col">
        <a href="<?= esc($buildQueueUrl(['direction' => 'incoming', 'status' => 'issued', 'page' => 1]), 'attr') ?>" class="text-decoration-none">
            <div class="card h-100">
                <div class="card-body py-2 px-3">
                    <div class="small text-muted"><?= lang('Clergy.transferKpiAwaitingReceipt') ?></div>
                    <div class="fs-4 fw-semibold text-warning"><?= (int) ($queueSummary['incoming_awaiting_receipt'] ?? 0) ?></div>
                </div>
            </div>
        </a>
    </div>
    <div class="col">
        <a href="<?= esc($buildQueueUrl(['direction' => 'incoming', 'status' => 'issued', 'page' => 1]), 'attr') ?>" class="text-decoration-none">
            <div class="card h-100">
                <div class="card-body py-2 px-3">
                    <div class="small text-muted"><?= lang('Clergy.transferKpiAwaitingDecision') ?></div>
                    <div class="fs-4 fw-semibold text-secondary"><?= (int) ($queueSummary['incoming_awaiting_decision'] ?? 0) ?></div>
                </div>
            </div>
        </a>
    </div>
    <div class="col">
        <a href="<?= esc($buildQueueUrl(['direction' => 'all', 'status' => 'expiring_soon', 'page' => 1]), 'attr') ?>" class="text-decoration-none">
            <div class="card h-100">
                <div class="card-body py-2 px-3">
                    <div class="small text-muted"><?= lang('Clergy.transferKpiExpiringSoon') ?></div>
                    <div class="fs-4 fw-semibold text-danger"><?= (int) ($queueSummary['expiring_soon'] ?? 0) ?></div>
                </div>
            </div>
        </a>
    </div>
</div>

<div class="collapse <?= $filtersActive ? 'show' : '' ?> mb-3" id="transferFiltersCollapse">
    <div class="card card-body filter-panel-body">
        <form method="get" action="<?= base_url($queueBasePath) ?>" class="row g-2 align-items-end">
            <?php if ($perPage !== 10): ?>
                <input type="hidden" name="per_page" value="<?= $perPage ?>">
            <?php endif; ?>
            <div class="col-md-3">
                <label for="filterSearch" class="form-label small mb-1"><?= lang('App.search') ?></label>
                <input type="text" name="q" id="filterSearch" class="form-control form-control-sm"
                    value="<?= esc($filterQ, 'attr') ?>" placeholder="Cleric, diocese, or ref...">
            </div>
            <div class="col-md-3">
                <label for="filterDirection" class="form-label small mb-1"><?= lang('Clergy.transferDirectionLabel') ?></label>
                <select name="direction" id="filterDirection" class="form-select form-select-sm">
                    <option value="all" <?= $filterDirection === 'all' ? 'selected' : '' ?>><?= lang('Clergy.transferDirectionAll') ?></option>
                    <option value="outgoing" <?= $filterDirection === 'outgoing' ? 'selected' : '' ?>><?= lang('Clergy.transferDirectionOutgoing') ?></option>
                    <option value="incoming" <?= $filterDirection === 'incoming' ? 'selected' : '' ?>><?= lang('Clergy.transferDirectionIncoming') ?></option>
                </select>
            </div>
            <div class="col-md-3">
                <label for="filterStatus" class="form-label small mb-1"><?= lang('Clergy.colStatus') ?></label>
                <select name="status" id="filterStatus" class="form-select form-select-sm">
                    <option value="" <?= $filterStatus === '' ? 'selected' : '' ?>><?= lang('App.all') ?></option>
                    <option value="open" <?= $filterStatus === 'open' ? 'selected' : '' ?>><?= lang('Clergy.transferStatusOpen') ?></option>
                    <option value="expiring_soon" <?= $filterStatus === 'expiring_soon' ? 'selected' : '' ?>><?= lang('Clergy.transferStatusExpiringSoon') ?></option>
                    <?php foreach (['requested', 'issued', 'on_hold', 'accepted', 'declined', 'refused', 'withdrawn', 'void'] as $st): ?>
                        <option value="<?= $st ?>" <?= $filterStatus === $st ? 'selected' : '' ?>>
                            <?= esc(lang('Clergy.transferStatus.' . $st)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-primary flex-fill">
                    <i class="bi bi-funnel me-1" aria-hidden="true"></i><?= lang('Services.apply') ?>
                </button>
                <a href="<?= esc($buildQueueUrl(['direction' => 'all', 'status' => '', 'q' => '', 'page' => 1]), 'attr') ?>" class="btn btn-sm btn-outline-secondary flex-fill">
                    <?= lang('App.clear') ?>
                </a>
            </div>
        </form>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-envelope-paper me-1" aria-hidden="true"></i><?= esc($diocese['name'] ?? '') ?> — <?= lang('Clergy.transfersTitle') ?></span>
        <span class="badge border border-secondary text-secondary fw-normal"><?= $totalRows ?></span>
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
                            $tid = (int) ($t['id'] ?? 0);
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
                            $attestations = $t['attestations'] ?? [];
                            $filterAtts = static fn (string $act): array => array_values(array_filter($attestations, static fn ($a) => ($a['action'] ?? '') === $act));
                            $hasAttested = static function (array $atts) use ($currentUserId): bool {
                                foreach ($atts as $a) {
                                    if ((int) ($a['member_user_id'] ?? 0) === $currentUserId) {
                                        return true;
                                    }
                                }
                                return false;
                            };
                            $issueAtts = $filterAtts('issue');
                            $refuseAtts = $filterAtts('refuse');
                            $acceptAtts = $filterAtts('accept');
                            $declineAtts = $filterAtts('decline');
                            $resumeAtts = $filterAtts('resume');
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
                            $clericName = (string) ($t['cleric_name'] ?? ('#' . (int) ($t['person_id'] ?? 0)));
                            $dossierUrl = base_url('diocese/clergy-transfers/' . $tid);
                            ?>
                            <tr>
                                <td>
                                    <div class="fw-semibold">
                                        <a href="<?= esc($dossierUrl, 'attr') ?>" class="text-decoration-none"><?= esc($clericName) ?></a>
                                    </div>
                                    <small class="text-muted">
                                        <?= esc(lang('Clergy.order.' . (string) ($t['order_code'] ?? 'priest'))) ?>
                                        <?php if (! empty($t['called_to_cure'])): ?>
                                            &middot; <span class="badge border border-primary text-primary fw-normal"><?= lang('Clergy.transferCalledToCureBadge') ?></span>
                                        <?php endif; ?>
                                        <?php if (($t['initiation_channel'] ?? '') === 'diocesan_office'): ?>
                                            &middot; <span class="badge border border-secondary text-secondary fw-normal"><?= lang('Clergy.transferDiocesanIntakeBadge') ?></span>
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
                                    <?php if (! empty($t['delivered_to_cleric_on'])): ?>
                                        <div><span class="badge border border-primary text-primary fw-normal"><?= lang('Clergy.transferDeliveredBadge') ?> <?= esc((string) $t['delivered_to_cleric_on']) ?></span></div>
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
                                        <div class="small text-muted"><?= esc(lang('Clergy.transferReason.' . (string) $t['decision_reason_code'])) ?></div>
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
                                            <li>
                                                <button type="button" class="dropdown-item js-open-dossier"
                                                    data-href="<?= esc($dossierUrl, 'attr') ?>">
                                                    <i class="bi bi-folder2-open me-2" aria-hidden="true"></i><?= lang('Clergy.transferViewDossier') ?>
                                                </button>
                                            </li>

                                            <?php if (! empty($t['can_prepare'])): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-open-prepare"
                                                        data-transfer-id="<?= $tid ?>"
                                                        data-cleric-name="<?= esc($clericName, 'attr') ?>"
                                                        data-pension-ref="<?= esc((string) ($t['pension_statement_reference'] ?? ''), 'attr') ?>"
                                                        data-letters-ref="<?= esc((string) ($t['letters_evidence_reference'] ?? ''), 'attr') ?>">
                                                        <i class="bi bi-clipboard-check me-2" aria-hidden="true"></i><?= lang('Clergy.transferPrepareDraftAction') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isOutgoing && $st === 'requested' && $can_act_directly): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-open-issue"
                                                        data-transfer-id="<?= $tid ?>"
                                                        data-cleric-name="<?= esc($clericName, 'attr') ?>"
                                                        data-route="<?= esc((string) ($t['from_diocese_name'] ?? '') . ' -> ' . (string) ($t['to_diocese_name'] ?? ''), 'attr') ?>"
                                                        data-pension-ref="<?= esc((string) ($t['pension_statement_reference'] ?? ''), 'attr') ?>"
                                                        data-letters-ref="<?= esc((string) ($t['letters_evidence_reference'] ?? ''), 'attr') ?>"
                                                        data-discipline="<?= esc(json_encode($t['recent_discipline'] ?? []), 'attr') ?>">
                                                        <i class="bi bi-file-earmark-check me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionIssue') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isOutgoing && $st === 'requested' && $committee_seat !== null): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-open-attest"
                                                        data-transfer-id="<?= $tid ?>"
                                                        data-action="issue"
                                                        data-cleric-name="<?= esc($clericName, 'attr') ?>"
                                                        data-count="<?= count($issueAtts) ?>"
                                                        data-threshold="<?= $issueThreshold ?>"
                                                        data-meeting-date="<?= esc((string) ($issueAtts[0]['meeting_date'] ?? ''), 'attr') ?>"
                                                        data-minutes-ref="<?= esc((string) ($issueAtts[0]['minutes_reference'] ?? ''), 'attr') ?>"
                                                        data-pension-ref="<?= esc((string) ($t['pension_statement_reference'] ?? ''), 'attr') ?>"
                                                        data-attestations="<?= esc(json_encode($issueAtts), 'attr') ?>"
                                                        data-already-attested="<?= $hasAttested($issueAtts) ? '1' : '0' ?>">
                                                        <i class="bi bi-pen me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionAttestIssue') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if (! empty($t['can_deliver'])): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-open-deliver"
                                                        data-transfer-id="<?= $tid ?>"
                                                        data-cleric-name="<?= esc($clericName, 'attr') ?>"
                                                        data-delivery-method="<?= esc((string) ($t['delivery_method'] ?? 'certified_mail'), 'attr') ?>"
                                                        data-delivery-ref="<?= esc((string) ($t['delivery_reference'] ?? ''), 'attr') ?>">
                                                        <i class="bi bi-send-check me-2" aria-hidden="true"></i><?= lang('Clergy.transferRecordDeliveryAction') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if (! empty($t['can_acknowledge_intent'])): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-ack-intent"
                                                        data-transfer-id="<?= $tid ?>">
                                                        <i class="bi bi-hand-thumbs-up me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionAckIntent') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isIncoming && $st === 'issued' && ! empty($t['can_record_receipt']) && empty($t['received_on'])): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-open-receive"
                                                        data-transfer-id="<?= $tid ?>"
                                                        data-issued-on="<?= esc((string) ($t['issued_on'] ?? ''), 'attr') ?>"
                                                        data-valid-until="<?= esc((string) ($t['valid_until'] ?? ''), 'attr') ?>">
                                                        <i class="bi bi-calendar-check me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionMarkReceived') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isIncoming && $st === 'issued' && $can_act_directly): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-open-accept"
                                                        data-transfer-id="<?= $tid ?>"
                                                        data-cleric-name="<?= esc($clericName, 'attr') ?>"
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
                                                        data-transfer-id="<?= $tid ?>"
                                                        data-action="accept"
                                                        data-cleric-name="<?= esc($clericName, 'attr') ?>"
                                                        data-count="<?= count($acceptAtts) ?>"
                                                        data-threshold="<?= $acceptThreshold ?>"
                                                        data-meeting-date="<?= esc((string) ($acceptAtts[0]['meeting_date'] ?? ''), 'attr') ?>"
                                                        data-minutes-ref="<?= esc((string) ($acceptAtts[0]['minutes_reference'] ?? ''), 'attr') ?>"
                                                        data-received-on="<?= esc((string) ($t['received_on'] ?? ''), 'attr') ?>"
                                                        data-attestations="<?= esc(json_encode($acceptAtts), 'attr') ?>"
                                                        data-already-attested="<?= $hasAttested($acceptAtts) ? '1' : '0' ?>">
                                                        <i class="bi bi-pen me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionAttestAccept') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isIncoming && $st === 'issued' && ! empty($t['received_on']) && ($can_act_directly || $isCommitteeOfficer)): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item text-warning js-open-hold"
                                                        data-transfer-id="<?= $tid ?>">
                                                        <i class="bi bi-pause-circle me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionPlaceHold') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isIncoming && $st === 'on_hold' && $can_act_directly): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-open-resume"
                                                        data-transfer-id="<?= $tid ?>">
                                                        <i class="bi bi-play-circle me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionResumeHold') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isIncoming && $st === 'on_hold' && $committee_seat !== null): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-open-attest"
                                                        data-transfer-id="<?= $tid ?>"
                                                        data-action="resume"
                                                        data-cleric-name="<?= esc($clericName, 'attr') ?>"
                                                        data-count="<?= count($resumeAtts) ?>"
                                                        data-threshold="<?= $resumeThreshold ?>"
                                                        data-meeting-date="<?= esc((string) ($resumeAtts[0]['meeting_date'] ?? ''), 'attr') ?>"
                                                        data-minutes-ref="<?= esc((string) ($resumeAtts[0]['minutes_reference'] ?? ''), 'attr') ?>"
                                                        data-attestations="<?= esc(json_encode($resumeAtts), 'attr') ?>"
                                                        data-already-attested="<?= $hasAttested($resumeAtts) ? '1' : '0' ?>">
                                                        <i class="bi bi-play-circle me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionAttestResume') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isIncoming && $st === 'accepted' && empty($t['certificate_issued_on']) && ($can_act_directly || $isCommitteeOfficer)): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item text-success js-open-certificate"
                                                        data-transfer-id="<?= $tid ?>"
                                                        data-cleric-name="<?= esc($clericName, 'attr') ?>"
                                                        data-accepted-on="<?= esc((string) ($t['accepted_on'] ?? ''), 'attr') ?>">
                                                        <i class="bi bi-award me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionIssueCertificate') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if (! empty($t['letters_text']) || ! empty($t['certificate_text'])): ?>
                                                <li>
                                                    <button type="button" class="dropdown-item js-view-canonical-doc"
                                                        data-transfer-id="<?= $tid ?>"
                                                        data-letters="<?= esc((string) ($t['letters_text'] ?? ''), 'attr') ?>"
                                                        data-certificate="<?= esc((string) ($t['certificate_text'] ?? ''), 'attr') ?>">
                                                        <i class="bi bi-journal-text me-2" aria-hidden="true"></i><?= lang('Clergy.transferViewCanonicalText') ?>
                                                    </button>
                                                </li>
                                            <?php endif; ?>

                                            <?php if ($isOutgoing && $st === 'requested' && ($can_act_directly || $committee_seat !== null || ! empty($t['can_withdraw']))): ?>
                                                <li><hr class="dropdown-divider"></li>
                                                <?php if ($can_act_directly): ?>
                                                    <li>
                                                        <button type="button" class="dropdown-item text-danger js-open-refuse"
                                                            data-transfer-id="<?= $tid ?>"
                                                            data-cleric-name="<?= esc($clericName, 'attr') ?>">
                                                            <i class="bi bi-x-circle me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionRefuse') ?>
                                                        </button>
                                                    </li>
                                                <?php endif; ?>
                                                <?php if ($committee_seat !== null): ?>
                                                    <li>
                                                        <button type="button" class="dropdown-item text-danger js-open-attest"
                                                            data-transfer-id="<?= $tid ?>"
                                                            data-action="refuse"
                                                            data-cleric-name="<?= esc($clericName, 'attr') ?>"
                                                            data-count="<?= count($refuseAtts) ?>"
                                                            data-threshold="<?= $refuseThreshold ?>"
                                                            data-meeting-date="<?= esc((string) ($refuseAtts[0]['meeting_date'] ?? ''), 'attr') ?>"
                                                            data-minutes-ref="<?= esc((string) ($refuseAtts[0]['minutes_reference'] ?? ''), 'attr') ?>"
                                                            data-attestations="<?= esc(json_encode($refuseAtts), 'attr') ?>"
                                                            data-already-attested="<?= $hasAttested($refuseAtts) ? '1' : '0' ?>">
                                                            <i class="bi bi-x-circle me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionAttestRefuse') ?>
                                                        </button>
                                                    </li>
                                                <?php endif; ?>
                                                <?php if (! empty($t['can_withdraw'])): ?>
                                                    <li>
                                                        <button type="button" class="dropdown-item text-danger js-open-withdraw"
                                                            data-transfer-id="<?= $tid ?>">
                                                            <i class="bi bi-arrow-counterclockwise me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionWithdraw') ?>
                                                        </button>
                                                    </li>
                                                <?php endif; ?>
                                            <?php endif; ?>

                                            <?php if ($isIncoming && in_array($st, ['issued', 'on_hold'], true) && ($can_act_directly || $committee_seat !== null)): ?>
                                                <li><hr class="dropdown-divider"></li>
                                                <?php if ($can_act_directly): ?>
                                                    <li>
                                                        <button type="button" class="dropdown-item text-danger js-open-decline"
                                                            data-transfer-id="<?= $tid ?>"
                                                            data-called-to-cure="<?= ! empty($t['called_to_cure']) ? '1' : '0' ?>">
                                                            <i class="bi bi-slash-circle me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionDecline') ?>
                                                        </button>
                                                    </li>
                                                <?php endif; ?>
                                                <?php if ($committee_seat !== null): ?>
                                                    <li>
                                                        <button type="button" class="dropdown-item text-danger js-open-attest"
                                                            data-transfer-id="<?= $tid ?>"
                                                            data-action="decline"
                                                            data-called-to-cure="<?= ! empty($t['called_to_cure']) ? '1' : '0' ?>"
                                                            data-cleric-name="<?= esc($clericName, 'attr') ?>"
                                                            data-count="<?= count($declineAtts) ?>"
                                                            data-threshold="<?= $declineThreshold ?>"
                                                            data-meeting-date="<?= esc((string) ($declineAtts[0]['meeting_date'] ?? ''), 'attr') ?>"
                                                            data-minutes-ref="<?= esc((string) ($declineAtts[0]['minutes_reference'] ?? ''), 'attr') ?>"
                                                            data-attestations="<?= esc(json_encode($declineAtts), 'attr') ?>"
                                                            data-already-attested="<?= $hasAttested($declineAtts) ? '1' : '0' ?>">
                                                            <i class="bi bi-slash-circle me-2" aria-hidden="true"></i><?= lang('Clergy.transferActionAttestDecline') ?>
                                                        </button>
                                                    </li>
                                                <?php endif; ?>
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
    <?php if ($totalPages > 1): ?>
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 p-3 border-top">
            <div class="btn-group btn-group-sm" role="group" aria-label="Rows per page">
                <?php foreach ([10, 25, 50, 100] as $sz): ?>
                    <a href="<?= esc($buildQueueUrl(['per_page' => $sz, 'page' => 1]), 'attr') ?>"
                        class="btn <?= $perPage === $sz ? 'btn-primary' : 'btn-outline-primary' ?>"><?= $sz ?></a>
                <?php endforeach; ?>
            </div>
            <div class="btn-group btn-group-sm" role="group" aria-label="Pagination">
                <?php if ($currentPage > 1): ?>
                    <a href="<?= esc($buildQueueUrl(['page' => $currentPage - 1]), 'attr') ?>" class="btn btn-outline-secondary">Previous</a>
                <?php else: ?>
                    <button type="button" class="btn btn-outline-secondary" disabled>Previous</button>
                <?php endif; ?>
                <button type="button" class="btn btn-outline-secondary" disabled>Page <?= $currentPage ?> / <?= $totalPages ?></button>
                <?php if ($currentPage < $totalPages): ?>
                    <a href="<?= esc($buildQueueUrl(['page' => $currentPage + 1]), 'attr') ?>" class="btn btn-outline-secondary">Next</a>
                <?php else: ?>
                    <button type="button" class="btn btn-outline-secondary" disabled>Next</button>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<?= $this->endSection() ?>

<?= $this->section('modals') ?>
<?= view('Diocese\Views\ClergyTransfer/_initiate_modal', [
    'diocese_id'            => $diocese_id,
    'dioceses'              => $dioceses ?? [],
    'signification_methods' => $signification_methods ?? ['written_letter', 'email', 'in_person', 'portal'],
]) ?>
<?= view('Diocese\Views\ClergyTransfer/_prepare_modal') ?>
<?= view('Diocese\Views\ClergyTransfer/_deliver_modal', [
    'delivery_methods' => $delivery_methods ?? ['portal_and_email', 'email', 'certified_mail', 'in_person', 'courier'],
]) ?>
<?= view('Diocese\Views\ClergyTransfer/_issue_modal') ?>
<?= view('Diocese\Views\ClergyTransfer/_accept_modal') ?>
<?= view('Diocese\Views\ClergyTransfer/_attest_panel') ?>
<?= view('Diocese\Views\ClergyTransfer/_receive_modal') ?>
<?= view('Diocese\Views\ClergyTransfer/_decision_modal') ?>
<?= view('Diocese\Views\ClergyTransfer/_certificate_modal') ?>
<?= view('Diocese\Views\ClergyTransfer/_canonical_doc_modal') ?>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script {csp-script-nonce}>
(function () {
    const baseUrl = <?= json_encode(rtrim(base_url('diocese/clergy-transfers'), '/')) ?>;
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    const csrfHeader = document.querySelector('meta[name="csrf-header"]')?.content ?? 'X-CSRF-TOKEN';
    const refuseReasons = <?= json_encode($refuse_reasons) ?>;
    const declineReasons = <?= json_encode($decline_reasons) ?>;
    const errFallback = <?= json_encode(lang('Clergy.transferActionFailed')) ?>;
    const reasonLabels = {
        canonical_impediment: <?= json_encode(lang('Clergy.transferReason.canonical_impediment')) ?>,
        pending_discipline: <?= json_encode(lang('Clergy.transferReason.pending_discipline')) ?>,
        incomplete_pension_or_financial: <?= json_encode(lang('Clergy.transferReason.incomplete_pension_or_financial')) ?>,
        unverified_ordination: <?= json_encode(lang('Clergy.transferReason.unverified_ordination')) ?>,
        credible_information: <?= json_encode(lang('Clergy.transferReason.credible_information')) ?>,
        no_ministry_need: <?= json_encode(lang('Clergy.transferReason.no_ministry_need')) ?>,
        unverified_identity: <?= json_encode(lang('Clergy.transferReason.unverified_identity')) ?>,
        other_canonical: <?= json_encode(lang('Clergy.transferReason.other_canonical')) ?>,
        other: <?= json_encode(lang('Clergy.transferReason.other')) ?>,
    };

    function formatReason(code) {
        return reasonLabels[code] || code;
    }

    function clearInlineValidation(form) {
        if (!form) {
            return;
        }
        form.querySelectorAll('.is-invalid').forEach(function (el) {
            el.classList.remove('is-invalid');
        });
        form.querySelectorAll('.invalid-feedback.js-dyn-feedback').forEach(function (el) {
            el.remove();
        });
    }

    function applyInlineValidation(form, errors) {
        if (!form || !errors || typeof errors !== 'object') {
            return;
        }
        Object.keys(errors).forEach(function (field) {
            const input = form.querySelector('[name="' + field + '"]');
            if (!input) {
                return;
            }
            input.classList.add('is-invalid');
            const fb = document.createElement('div');
            fb.className = 'invalid-feedback js-dyn-feedback';
            fb.textContent = String(errors[field] || '');
            input.insertAdjacentElement('afterend', fb);
        });
    }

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
            const ctype = (r.headers.get('content-type') || '').toLowerCase();
            if (!ctype.includes('application/json')) {
                return { success: false, message: errFallback };
            }
            return r.json();
        }).catch(function () {
            return { success: false, message: errFallback };
        });
    }

    function notifyResult(data, form) {
        if (data && data.success) {
            if (typeof showAppToast === 'function') {
                showAppToast(data.message || 'Saved', 'success');
            }
            window.location.reload();
        } else {
            if (form && data && data.errors) {
                applyInlineValidation(form, data.errors);
            }
            const msg = (data && data.message) ? data.message : errFallback;
            if (typeof showAppToast === 'function') {
                showAppToast(msg, 'danger');
            } else {
                alert(msg);
            }
        }
    }

    // Dossier navigation
    document.querySelectorAll('.js-open-dossier').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (btn.dataset.href) {
                window.location.href = btn.dataset.href;
            }
        });
    });

    // Initiate Transfer intake modal
    const initiateForm = document.getElementById('initiateTransferForm');
    document.getElementById('btnOpenInitiateTransfer')?.addEventListener('click', function () {
        if (initiateForm) {
            clearInlineValidation(initiateForm);
            initiateForm.reset();
        }
        document.getElementById('initiatePersonId').value = '';
        document.getElementById('initiateSelectedCleric').classList.add('d-none');
        document.getElementById('initiateClergyResults').classList.add('d-none');
        document.getElementById('initiateClergyResults').innerHTML = '';
        const parishSel = document.getElementById('initiateToParish');
        parishSel.innerHTML = '<option value="">Select receiving diocese first...</option>';
        parishSel.disabled = true;
        new bootstrap.Modal(document.getElementById('initiateTransferModal')).show();
    });

    function runClergySearch() {
        const dioceseId = document.getElementById('initiateFromDioceseId').value;
        const q = document.getElementById('initiateClergySearchInput').value.trim();
        const box = document.getElementById('initiateClergyResults');
        box.innerHTML = '';
        fetch(baseUrl + '/clergy-search?diocese_id=' + encodeURIComponent(dioceseId) + '&q=' + encodeURIComponent(q), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        }).then(function (r) {
            return r.json();
        }).then(function (res) {
            const items = (res && res.data && res.data.items) ? res.data.items : [];
            if (items.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'list-group-item text-muted small';
                empty.textContent = 'No matching resident clergy found.';
                box.appendChild(empty);
            } else {
                items.forEach(function (item) {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2';
                    const left = document.createElement('span');
                    left.className = 'small';
                    left.textContent = (item.name || ('#' + item.person_id)) + (item.order_code ? ' (' + item.order_code + ')' : '');
                    btn.appendChild(left);
                    if (!item.eligible) {
                        const badge = document.createElement('span');
                        badge.className = 'badge border border-danger text-danger fw-normal';
                        badge.textContent = item.ineligible_reason || 'Ineligible';
                        btn.appendChild(badge);
                        btn.disabled = true;
                    } else {
                        btn.addEventListener('click', function () {
                            document.getElementById('initiatePersonId').value = item.person_id;
                            const sel = document.getElementById('initiateSelectedCleric');
                            sel.textContent = 'Selected: ' + (item.name || ('#' + item.person_id));
                            sel.classList.remove('d-none');
                            box.classList.add('d-none');
                        });
                    }
                    box.appendChild(btn);
                });
            }
            box.classList.remove('d-none');
        }).catch(function () {
            box.classList.add('d-none');
        });
    }

    document.getElementById('btnInitiateClergySearch')?.addEventListener('click', runClergySearch);

    document.getElementById('initiateToDiocese')?.addEventListener('change', function (e) {
        const toId = e.target.value;
        const parishSel = document.getElementById('initiateToParish');
        parishSel.innerHTML = '<option value="">None / Diocesan Office</option>';
        if (!toId) {
            parishSel.disabled = true;
            return;
        }
        fetch(baseUrl + '/parishes/' + encodeURIComponent(toId), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        }).then(function (r) {
            return r.json();
        }).then(function (res) {
            const parishes = (res && res.data && res.data.parishes) ? res.data.parishes : [];
            parishes.forEach(function (p) {
                const opt = document.createElement('option');
                opt.value = p.id;
                opt.textContent = p.name;
                parishSel.appendChild(opt);
            });
            parishSel.disabled = false;
        }).catch(function () {
            parishSel.disabled = false;
        });
    });

    initiateForm?.addEventListener('submit', function (e) {
        e.preventDefault();
        clearInlineValidation(initiateForm);
        postForm(baseUrl + '/store', {
            from_diocese_id: document.getElementById('initiateFromDioceseId').value,
            person_id: document.getElementById('initiatePersonId').value,
            to_diocese_id: document.getElementById('initiateToDiocese').value,
            to_parish_id: document.getElementById('initiateToParish').value,
            called_to_cure: document.getElementById('initiateCalledToCure').checked ? '1' : '0',
            signified_on: document.getElementById('initiateSignifiedOn').value,
            signification_method: document.getElementById('initiateSignificationMethod').value,
            request_evidence_reference: document.getElementById('initiateRequestEvidence').value,
            pension_statement_reference: document.getElementById('initiatePensionRef').value,
            letters_evidence_reference: document.getElementById('initiateLettersRef').value,
        }).then(function (d) { notifyResult(d, initiateForm); });
    });

    // Prepare draft references modal
    const prepareForm = document.getElementById('prepareTransferForm');
    document.querySelectorAll('.js-open-prepare').forEach(function (btn) {
        btn.addEventListener('click', function () {
            clearInlineValidation(prepareForm);
            document.getElementById('prepareTransferId').value = btn.dataset.transferId;
            document.getElementById('prepareClericName').textContent = btn.dataset.clericName || '';
            document.getElementById('preparePensionRef').value = btn.dataset.pensionRef || '';
            document.getElementById('prepareLettersRef').value = btn.dataset.lettersRef || '';
            new bootstrap.Modal(document.getElementById('prepareTransferModal')).show();
        });
    });

    prepareForm?.addEventListener('submit', function (e) {
        e.preventDefault();
        clearInlineValidation(prepareForm);
        const id = document.getElementById('prepareTransferId').value;
        postForm(baseUrl + '/' + id + '/prepare', {
            pension_statement_reference: document.getElementById('preparePensionRef').value,
            letters_evidence_reference: document.getElementById('prepareLettersRef').value,
        }).then(function (d) { notifyResult(d, prepareForm); });
    });

    // Record delivery modal
    const deliverForm = document.getElementById('deliverTransferForm');
    document.querySelectorAll('.js-open-deliver').forEach(function (btn) {
        btn.addEventListener('click', function () {
            clearInlineValidation(deliverForm);
            document.getElementById('deliverTransferId').value = btn.dataset.transferId;
            document.getElementById('deliverClericName').textContent = btn.dataset.clericName || '';
            document.getElementById('deliverMethodSelect').value = btn.dataset.deliveryMethod || 'certified_mail';
            document.getElementById('deliverReferenceInput').value = btn.dataset.deliveryRef || '';
            document.getElementById('deliverResendNotice').checked = false;
            new bootstrap.Modal(document.getElementById('deliverTransferModal')).show();
        });
    });

    deliverForm?.addEventListener('submit', function (e) {
        e.preventDefault();
        clearInlineValidation(deliverForm);
        const id = document.getElementById('deliverTransferId').value;
        postForm(baseUrl + '/' + id + '/deliver', {
            delivery_method: document.getElementById('deliverMethodSelect').value,
            delivery_reference: document.getElementById('deliverReferenceInput').value,
            delivered_at: document.getElementById('deliverDateInput').value,
            resend_notice: document.getElementById('deliverResendNotice').checked ? '1' : '0',
        }).then(function (d) { notifyResult(d, deliverForm); });
    });

    // Issue Letters Dimissory modal
    const issueForm = document.getElementById('issueLettersForm');
    document.querySelectorAll('.js-open-issue').forEach(function (btn) {
        btn.addEventListener('click', function () {
            clearInlineValidation(issueForm);
            document.getElementById('issueTransferId').value = btn.dataset.transferId;
            document.getElementById('issueClericName').textContent = btn.dataset.clericName || '';
            document.getElementById('issueRouteSummary').textContent = btn.dataset.route || '';
            document.getElementById('issueLettersEvidence').value = btn.dataset.lettersRef || '';
            document.getElementById('issuePensionStatementRef').value = btn.dataset.pensionRef || '';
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

    issueForm?.addEventListener('submit', function (e) {
        e.preventDefault();
        clearInlineValidation(issueForm);
        const id = document.getElementById('issueTransferId').value;
        postForm(baseUrl + '/' + id + '/issue', {
            letters_evidence_reference: document.getElementById('issueLettersEvidence').value,
            pension_statement_reference: document.getElementById('issuePensionStatementRef').value,
            good_standing_certified: document.getElementById('issueGoodStandingCert').checked ? '1' : '0',
        }).then(function (d) { notifyResult(d, issueForm); });
    });

    // Accept Letters Dimissory modal
    const acceptForm = document.getElementById('acceptLettersForm');
    document.querySelectorAll('.js-open-accept').forEach(function (btn) {
        btn.addEventListener('click', function () {
            clearInlineValidation(acceptForm);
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

    acceptForm?.addEventListener('submit', function (e) {
        e.preventDefault();
        clearInlineValidation(acceptForm);
        const id = document.getElementById('acceptTransferId').value;
        postForm(baseUrl + '/' + id + '/accept', {
            acceptance_evidence_reference: document.getElementById('acceptEvidenceRef').value,
            received_on: document.getElementById('acceptReceivedOn').value,
            prior_refusal_cleared: document.getElementById('acceptPriorRefusalCleared').checked ? '1' : '0',
        }).then(function (d) { notifyResult(d, acceptForm); });
    });

    // Standing Committee attestation modal
    const attestForm = document.getElementById('attestTransferForm');
    document.querySelectorAll('.js-open-attest').forEach(function (btn) {
        btn.addEventListener('click', function () {
            clearInlineValidation(attestForm);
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

            const alreadyWarn = document.getElementById('attestAlreadyWarning');
            if (alreadyWarn) {
                alreadyWarn.classList.toggle('d-none', btn.dataset.alreadyAttested !== '1');
            }
            const existingBox = document.getElementById('attestExistingBox');
            const existingList = document.getElementById('attestExistingList');
            if (existingBox && existingList) {
                existingList.innerHTML = '';
                const atts = JSON.parse(btn.dataset.attestations || '[]');
                atts.forEach(function (a) {
                    const li = document.createElement('li');
                    li.className = 'list-group-item py-1 px-2';
                    li.textContent = (a.role_code || 'Member') + ' · ' + (a.meeting_date || '') + ' · ' + (a.minutes_reference || '');
                    existingList.appendChild(li);
                });
                existingBox.classList.toggle('d-none', atts.length === 0);
            }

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
                    opt.textContent = formatReason(r);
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

    attestForm?.addEventListener('submit', function (e) {
        e.preventDefault();
        clearInlineValidation(attestForm);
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
        postForm(baseUrl + '/' + id + '/attest', payload).then(function (d) { notifyResult(d, attestForm); });
    });

    // Certificate modal
    const certForm = document.getElementById('issueCertificateForm');
    document.querySelectorAll('.js-open-certificate').forEach(function (btn) {
        btn.addEventListener('click', function () {
            clearInlineValidation(certForm);
            document.getElementById('certificateTransferId').value = btn.dataset.transferId;
            document.getElementById('certificateClericName').textContent = btn.dataset.clericName || '';
            const dateInput = document.getElementById('certificateIssuedOnInput');
            dateInput.min = btn.dataset.acceptedOn || '';
            dateInput.value = '<?= date('Y-m-d') ?>';
            new bootstrap.Modal(document.getElementById('issueCertificateModal')).show();
        });
    });

    certForm?.addEventListener('submit', function (e) {
        e.preventDefault();
        clearInlineValidation(certForm);
        const id = document.getElementById('certificateTransferId').value;
        postForm(baseUrl + '/' + id + '/issue-certificate', {
            certificate_issued_on: document.getElementById('certificateIssuedOnInput').value,
        }).then(function (d) { notifyResult(d, certForm); });
    });

    // Acknowledge intent
    document.querySelectorAll('.js-ack-intent').forEach(function (btn) {
        btn.addEventListener('click', function () {
            postForm(baseUrl + '/' + btn.dataset.transferId + '/acknowledge-intent', {})
                .then(function (d) { notifyResult(d, null); });
        });
    });

    // Mark received modal
    const receiveForm = document.getElementById('receiveLettersForm');
    document.querySelectorAll('.js-open-receive').forEach(function (btn) {
        btn.addEventListener('click', function () {
            clearInlineValidation(receiveForm);
            document.getElementById('receiveTransferId').value = btn.dataset.transferId;
            new bootstrap.Modal(document.getElementById('receiveLettersModal')).show();
        });
    });

    receiveForm?.addEventListener('submit', function (e) {
        e.preventDefault();
        clearInlineValidation(receiveForm);
        const id = document.getElementById('receiveTransferId').value;
        postForm(baseUrl + '/' + id + '/receive', {
            received_on: document.getElementById('receiveDateInput').value,
        }).then(function (d) { notifyResult(d, receiveForm); });
    });

    // Generic decision modal (Refuse, Decline, Hold, Resume, Withdraw)
    const decisionForm = document.getElementById('decisionForm');
    function openDecisionModal(title, url, reasons, requireEvidence = true) {
        clearInlineValidation(decisionForm);
        document.getElementById('decisionModalTitle').textContent = title;
        document.getElementById('decisionUrl').value = url;
        const evInput = document.getElementById('decisionEvidenceInput');
        evInput.value = '';
        evInput.required = requireEvidence;
        const reqMark = document.getElementById('decisionEvidenceReqMark');
        if (reqMark) {
            reqMark.classList.toggle('d-none', !requireEvidence);
        }
        const group = document.getElementById('decisionReasonGroup');
        const sel = document.getElementById('decisionReasonSelect');
        sel.innerHTML = '';
        if (reasons && reasons.length > 0) {
            reasons.forEach(function (r) {
                const opt = document.createElement('option');
                opt.value = r;
                opt.textContent = formatReason(r);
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
            openDecisionModal(<?= json_encode(lang('Clergy.transferActionRefuse')) ?>, baseUrl + '/' + btn.dataset.transferId + '/refuse', refuseReasons, true);
        });
    });

    document.querySelectorAll('.js-open-decline').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const called = btn.dataset.calledToCure === '1';
            const allowed = called ? declineReasons.filter(function (r) { return r !== 'no_ministry_need'; }) : declineReasons;
            openDecisionModal(<?= json_encode(lang('Clergy.transferActionDecline')) ?>, baseUrl + '/' + btn.dataset.transferId + '/decline', allowed, true);
        });
    });

    document.querySelectorAll('.js-open-hold').forEach(function (btn) {
        btn.addEventListener('click', function () {
            openDecisionModal(<?= json_encode(lang('Clergy.transferActionPlaceHold')) ?>, baseUrl + '/' + btn.dataset.transferId + '/hold', [], true);
        });
    });

    document.querySelectorAll('.js-open-resume').forEach(function (btn) {
        btn.addEventListener('click', function () {
            openDecisionModal(<?= json_encode(lang('Clergy.transferActionResumeHold')) ?>, baseUrl + '/' + btn.dataset.transferId + '/resume', [], true);
        });
    });

    document.querySelectorAll('.js-open-withdraw').forEach(function (btn) {
        btn.addEventListener('click', function () {
            openDecisionModal(<?= json_encode(lang('Clergy.transferActionWithdraw')) ?>, baseUrl + '/' + btn.dataset.transferId + '/withdraw', [], false);
        });
    });

    decisionForm?.addEventListener('submit', function (e) {
        e.preventDefault();
        clearInlineValidation(decisionForm);
        const payload = { evidence_reference: document.getElementById('decisionEvidenceInput').value };
        const sel = document.getElementById('decisionReasonSelect');
        if (!document.getElementById('decisionReasonGroup').classList.contains('d-none')) {
            payload.reason_code = sel.value;
        }
        postForm(document.getElementById('decisionUrl').value, payload)
            .then(function (d) { notifyResult(d, decisionForm); });
    });

    // Canonical document preview modal
    document.querySelectorAll('.js-view-canonical-doc').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const tid = btn.dataset.transferId || '';
            const letters = btn.dataset.letters || '';
            const cert = btn.dataset.certificate || '';
            document.getElementById('canonicalLettersBlock').classList.toggle('d-none', letters === '');
            document.getElementById('canonicalLettersText').textContent = letters;
            const printLettersLink = document.getElementById('canonicalPrintLettersLink');
            if (printLettersLink) {
                printLettersLink.href = baseUrl + '/' + tid + '/print/letters';
                printLettersLink.classList.toggle('d-none', letters === '' || tid === '');
            }
            document.getElementById('canonicalCertBlock').classList.toggle('d-none', cert === '');
            document.getElementById('canonicalCertText').textContent = cert;
            const printCertLink = document.getElementById('canonicalPrintCertLink');
            if (printCertLink) {
                printCertLink.href = baseUrl + '/' + tid + '/print/certificate';
                printCertLink.classList.toggle('d-none', cert === '' || tid === '');
            }
            new bootstrap.Modal(document.getElementById('canonicalDocModal')).show();
        });
    });
}());
</script>
<?= $this->endSection() ?>
