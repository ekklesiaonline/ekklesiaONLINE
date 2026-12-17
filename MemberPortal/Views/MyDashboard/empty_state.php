<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>

<?= $this->include('MemberPortal\Views\partials/_personal_hub_nav') ?>

<?php
$emptyStateKind = (string) ($empty_state_kind ?? 'no_parish');
$isClergyEmptyState = ! empty($is_clergy_empty_state);

$stateBadgeColor = 'info';
$stateIcon = 'bi-buildings';
$stateTitle = lang('Dashboard.meNoParishTitle');
$stateBody = lang('Dashboard.meNoParishBody');

if ($emptyStateKind === 'missing_profile') {
    $stateBadgeColor = 'warning';
    $stateIcon = 'bi-person-exclamation';
    $stateTitle = lang('Dashboard.meMissingProfileTitle');
    $stateBody = lang('Dashboard.meMissingProfileBody');
} elseif ($emptyStateKind === 'identity_unavailable') {
    $stateBadgeColor = 'warning';
    $stateIcon = 'bi-person-badge';
    $stateTitle = lang('Dashboard.meIdentityUnavailableTitle');
    $stateBody = lang('Dashboard.meIdentityUnavailableBody');
} elseif ($isClergyEmptyState) {
    $stateBadgeColor = 'info';
    $stateIcon = 'bi-person-check';
    $stateTitle = lang('Dashboard.meClergyNoParishTitle');
    $stateBody = lang('Profile.clergyJoinParishManagedByDiocese');
}
?>

<div class="row justify-content-center">
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h5 class="mb-0">
                    <i class="bi <?= esc($stateIcon, 'attr') ?>" aria-hidden="true"></i>
                    <?= esc($stateTitle) ?>
                </h5>
                <span class="badge border border-<?= $stateBadgeColor ?> text-<?= $stateBadgeColor ?> fw-normal">
                    <?= esc(lang('Dashboard.meEmptyStateStatusBadge')) ?>
                </span>
            </div>
            <div class="card-body">
                <p class="mb-3"><?= esc($stateBody) ?></p>

                <div class="d-flex flex-wrap gap-2">
                    <?php if ($emptyStateKind === 'no_parish' && ! $isClergyEmptyState): ?>
                        <a href="<?= esc(base_url('profile/join-parish'), 'attr') ?>" class="btn btn-outline-success">
                            <i class="bi bi-building-add" aria-hidden="true"></i>
                            <?= esc(lang('Profile.joinParishTitle')) ?>
                        </a>
                        <a href="<?= esc(base_url('profile'), 'attr') ?>" class="btn btn-outline-secondary">
                            <i class="bi bi-person-gear" aria-hidden="true"></i>
                            <?= esc(lang('App.navProfileSettings')) ?>
                        </a>
                    <?php elseif ($emptyStateKind === 'no_parish' && $isClergyEmptyState): ?>
                        <a href="<?= esc(base_url('clergy/dashboard'), 'attr') ?>" class="btn btn-outline-primary">
                            <i class="bi bi-speedometer2" aria-hidden="true"></i>
                            <?= esc(lang('App.dashboard')) ?>
                        </a>
                        <a href="<?= esc(base_url('profile'), 'attr') ?>" class="btn btn-outline-secondary">
                            <i class="bi bi-person-gear" aria-hidden="true"></i>
                            <?= esc(lang('App.navProfileSettings')) ?>
                        </a>
                    <?php elseif ($emptyStateKind === 'identity_unavailable'): ?>
                        <a href="<?= esc(base_url('profile'), 'attr') ?>" class="btn btn-outline-secondary">
                            <i class="bi bi-person-gear" aria-hidden="true"></i>
                            <?= esc(lang('App.navProfileSettings')) ?>
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?= $this->endSection() ?>
