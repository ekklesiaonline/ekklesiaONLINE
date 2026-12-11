<?= $this->extend('Diocese\Views\layouts/main') ?>

<?= $this->section('content') ?>

<?php
$transferId = (int) ($transfer['id'] ?? 0);
$statusCode = (string) ($transfer['status_code'] ?? 'requested');
$statusColor = match ($statusCode) {
    'accepted'            => 'success',
    'issued'              => 'primary',
    'on_hold'             => 'warning',
    'refused', 'declined' => 'danger',
    'withdrawn', 'void'   => 'secondary',
    default               => 'info',
};
$clericName = trim((string) (($transfer['person_first_name'] ?? $transfer['profile_first_name'] ?? '') . ' ' . ($transfer['person_last_name'] ?? $transfer['profile_last_name'] ?? '')));
if ($clericName === '') {
    $clericName = '#' . (int) ($transfer['person_id'] ?? 0);
}
?>

<div class="d-flex justify-content-start align-items-center flex-wrap gap-2 mb-3">
    <a href="<?= base_url('diocese/clergy-transfers') ?>" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1" aria-hidden="true"></i><?= lang('Clergy.navClergyTransfers') ?>
    </a>
    <?php if (! empty($letters_text)): ?>
        <a href="<?= base_url('diocese/clergy-transfers/' . $transferId . '/print/letters') ?>" target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-printer me-1" aria-hidden="true"></i>Letters Dimissory
        </a>
    <?php endif; ?>
    <?php if (! empty($certificate_text)): ?>
        <a href="<?= base_url('diocese/clergy-transfers/' . $transferId . '/print/certificate') ?>" target="_blank" rel="noopener" class="btn btn-outline-success btn-sm">
            <i class="bi bi-printer me-1" aria-hidden="true"></i>Certificate
        </a>
    <?php endif; ?>
    <span class="badge border border-<?= $statusColor ?> text-<?= $statusColor ?> fw-normal ms-auto">
        <?= esc(lang('Clergy.transferStatus.' . $statusCode)) ?>
    </span>
</div>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><?= esc($clericName) ?> — #<?= $transferId ?></span>
        <span class="small text-muted">
            <?= esc((string) ($transfer['from_diocese_name'] ?? '')) ?> &rarr; <?= esc((string) ($transfer['to_diocese_name'] ?? '')) ?>
        </span>
    </div>
    <div class="card-body">
        <dl class="row mb-0">
            <dt class="col-sm-3">Order</dt>
            <dd class="col-sm-9"><?= esc((string) ($transfer['order_code'] ?? '—')) ?></dd>

            <dt class="col-sm-3">Initiation Channel</dt>
            <dd class="col-sm-9"><?= esc((string) ($transfer['initiation_channel'] ?? 'cleric_portal')) ?></dd>

            <dt class="col-sm-3">Signification</dt>
            <dd class="col-sm-9">
                <?= esc((string) ($transfer['signification_method'] ?? 'portal')) ?>
                <?php if (! empty($transfer['signified_on'])): ?>
                    (<?= esc((string) $transfer['signified_on']) ?>)
                <?php endif; ?>
                <?php if (! empty($transfer['request_evidence_reference'])): ?>
                    — <?= esc((string) $transfer['request_evidence_reference']) ?>
                <?php endif; ?>
            </dd>

            <dt class="col-sm-3">CPG Reference</dt>
            <dd class="col-sm-9"><?= esc((string) ($transfer['pension_statement_reference'] ?? '—')) ?></dd>

            <dt class="col-sm-3">Letters Reference</dt>
            <dd class="col-sm-9"><?= esc((string) ($transfer['letters_evidence_reference'] ?? '—')) ?></dd>

            <?php if (! empty($transfer['delivered_to_cleric_on']) || ! empty($transfer['delivery_method'])): ?>
                <dt class="col-sm-3">Delivery</dt>
                <dd class="col-sm-9">
                    <?= esc((string) ($transfer['delivery_method'] ?? '—')) ?>
                    <?php if (! empty($transfer['delivered_to_cleric_on'])): ?>
                        (<?= esc((string) $transfer['delivered_to_cleric_on']) ?>)
                    <?php endif; ?>
                    <?php if (! empty($transfer['delivery_reference'])): ?>
                        — <?= esc((string) $transfer['delivery_reference']) ?>
                    <?php endif; ?>
                </dd>
            <?php endif; ?>

            <dt class="col-sm-3">Canonical Dates</dt>
            <dd class="col-sm-9">
                Issued: <?= esc((string) ($transfer['issued_on'] ?? '—')) ?> |
                Valid Until: <?= esc((string) ($transfer['valid_until'] ?? '—')) ?> |
                Received: <?= esc((string) ($transfer['received_on'] ?? '—')) ?> |
                Accepted: <?= esc((string) ($transfer['accepted_on'] ?? '—')) ?> |
                Certificate: <?= esc((string) ($transfer['certificate_issued_on'] ?? '—')) ?>
            </dd>
        </dl>
    </div>
</div>

<?php if (! empty($recent_discipline)): ?>
    <div class="alert alert-warning mb-4" role="alert">
        <div class="fw-semibold mb-1">
            <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i><?= lang('Clergy.transferDisciplineHistoryHeading') ?>
        </div>
        <ul class="mb-0 small">
            <?php foreach ($recent_discipline as $disc): ?>
                <li>
                    <?= esc((string) ($disc['status_code'] ?? '')) ?>
                    (<?= esc((string) ($disc['effective_from'] ?? '')) ?> &ndash; <?= esc((string) ($disc['effective_to'] ?? 'present')) ?>)
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php
$hasConsequences = ! empty($sending_consequences['clergy_offices'])
    || ! empty($sending_consequences['committee_seats'])
    || ! empty($sending_consequences['parish_staff_roles']);
?>
<?php if ($hasConsequences): ?>
    <div class="card mb-4 border-warning">
        <div class="card-header"><?= lang('Clergy.transferCascadePreviewCardTitle') ?></div>
        <div class="card-body small">
            <?php if (! empty($sending_consequences['clergy_offices']) || ! empty($sending_consequences['committee_seats'])): ?>
                <p class="mb-1 fw-semibold">Offices &amp; Committee Seats Ended Automatically:</p>
                <ul class="mb-2">
                    <?php foreach (($sending_consequences['clergy_offices'] ?? []) as $office): ?>
                        <li><?= esc((string) ($office['title'] ?? $office['role_code'] ?? '')) ?><?= ! empty($office['parish_name']) ? ' — ' . esc((string) $office['parish_name']) : '' ?></li>
                    <?php endforeach; ?>
                    <?php foreach (($sending_consequences['committee_seats'] ?? []) as $seat): ?>
                        <li><?= esc((string) ($seat['title'] ?? $seat['role_code'] ?? '')) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if (! empty($sending_consequences['parish_staff_roles'])): ?>
                <p class="mb-0 text-warning">
                    Parish staff roles requiring manual review:
                    <?= esc(implode(', ', array_map(static fn (array $r): string => (string) ($r['parish_name'] ?? ''), $sending_consequences['parish_staff_roles']))) ?>
                </p>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php if (! empty($letters_text)): ?>
    <div class="card mb-4">
        <div class="card-header">Letters Dimissory</div>
        <div class="card-body">
            <pre class="mb-0 small" style="white-space: pre-wrap;"><?= esc((string) $letters_text) ?></pre>
        </div>
    </div>
<?php endif; ?>

<?php if (! empty($certificate_text)): ?>
    <div class="card mb-4">
        <div class="card-header">Certificate of Canonical Transfer (Canon III.9.4.e)</div>
        <div class="card-body">
            <pre class="mb-0 small" style="white-space: pre-wrap;"><?= esc((string) $certificate_text) ?></pre>
        </div>
    </div>
<?php endif; ?>

<?php if (! empty($attestations)): ?>
    <div class="card mb-4">
        <div class="card-header">Standing Committee Attestations</div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Action</th>
                            <th scope="col">Role</th>
                            <th scope="col">Meeting Date</th>
                            <th scope="col">Minutes</th>
                            <th scope="col">Evidence</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($attestations as $att): ?>
                            <tr>
                                <td><?= esc((string) ($att['action'] ?? '')) ?></td>
                                <td><?= esc((string) ($att['role_code'] ?? '')) ?></td>
                                <td><?= esc((string) ($att['meeting_date'] ?? '')) ?></td>
                                <td><?= esc((string) ($att['minutes_reference'] ?? '')) ?></td>
                                <td><?= esc((string) ($att['evidence_reference'] ?? '')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php if (! empty($audit_timeline)): ?>
    <div class="card mb-4">
        <div class="card-header"><?= lang('Clergy.transferAuditTrailHeading') ?></div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Event</th>
                            <th scope="col">Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($audit_timeline as $evt): ?>
                            <tr>
                                <td><?= esc((string) ($evt['action'] ?? '')) ?></td>
                                <td><?= esc((string) ($evt['created_at'] ?? '')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>

<?= $this->endSection() ?>
