<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>

<?php
$locale = service('request')->getLocale() ?: config('App')->defaultLocale;

$formatLocalizedDate = static function (?string $value, string $pattern, string $locale): string {
    if ($value === null || trim($value) === '' || $value === '0000-00-00') {
        return '-';
    }
    $timestamp = strtotime($value);
    if ($timestamp === false) {
        return (string) $value;
    }
    if (class_exists(\IntlDateFormatter::class)) {
        $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE, date_default_timezone_get());
        $formatter->setPattern($pattern);
        $formatted = $formatter->format($timestamp);
        if (is_string($formatted) && $formatted !== '') {
            return $formatted;
        }
    }
    return date('Y-m-d', $timestamp);
};

$formatCurrency = static function ($amount): string {
    return number_format((float) ($amount ?? 0), 2);
};

$profile      = $identity['profile'] ?? [];
$parishName   = $identity['parish_name'] ?? '';
$displayName  = trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''));
if ($displayName === '') {
    $displayName = auth()->user()->username ?? auth()->user()->email ?? 'User';
}

$membershipStatus = (string) ($profile['membership_status'] ?? 'pending');
$memberStatusColor = match ($membershipStatus) {
    'member' => 'success',
    'regular_attender' => 'primary',
    'visitor' => 'info',
    'pending' => 'warning',
    'deceased' => 'dark',
    default => 'secondary'
};

$isBaptized   = (bool) ($membership['is_baptized'] ?? 0);
$isConfirmed  = (bool) ($membership['is_confirmed'] ?? 0);
$isCommunicant = (bool) ($membership['is_communicant'] ?? 0);
$isGoodStanding = (bool) ($membership['good_standing_override'] ?? 0) || $membershipStatus === 'member';

$attendancePct = 0;
if (!empty($attendance_summary['total_services']) && $attendance_summary['total_services'] > 0) {
    $attendancePct = (int) round(($attendance_summary['attended_count'] / $attendance_summary['total_services']) * 100);
}

$onboardingMilestones = array_merge([
    'profile_completed'     => false,
    'parish_affiliated'     => false,
    'membership_status_set' => false,
    'family_linked'         => false,
], is_array($onboarding_milestones ?? null) ? $onboarding_milestones : []);
$completedMilestoneCount = count(array_filter($onboardingMilestones));
$operatorOnboardingCompleted = strtolower((string) ($onboarding['onboarding_status'] ?? '')) === 'completed';
$showOnboardingCard = !$operatorOnboardingCompleted && $completedMilestoneCount < count($onboardingMilestones);
$canViewFamily = auth()->loggedIn() && auth()->user()?->can('family.view') === true;
$canManageFamily = auth()->loggedIn() && auth()->user()?->can('family.manage') === true;
$familyActionLabel = $canManageFamily ? lang('Dashboard.manageFamilies') : lang('Dashboard.viewFamilies');

$profileMilestoneHref = !empty($onboardingMilestones['profile_completed'])
    ? base_url('profile')
    : (!empty($can_edit_profile) ? base_url('profile/edit') . '?return_to=' . rawurlencode('/me') : base_url('profile'));
$parishMilestoneHref = !empty($onboardingMilestones['parish_affiliated'])
    ? base_url('profile')
    : base_url('profile/join-parish');
$familyMilestoneHref = !empty($onboardingMilestones['family_linked'])
    ? '#family'
    : ($canViewFamily ? base_url('families') : '#family');

$onboardingMilestoneMeta = [
    'profile_completed' => [
        'href'  => $profileMilestoneHref,
        'icon'  => 'bi-person-check',
        'label' => lang('Dashboard.onboardingProfileComplete'),
        'help'  => !empty($onboardingMilestones['profile_completed'])
            ? lang('Dashboard.onboardingReviewProfile')
            : lang('Dashboard.onboardingProfileHelp'),
    ],
    'parish_affiliated' => [
        'href'  => $parishMilestoneHref,
        'icon'  => 'bi-geo-alt',
        'label' => lang('Dashboard.onboardingParishAffiliated'),
        'help'  => !empty($onboardingMilestones['parish_affiliated'])
            ? lang('Dashboard.onboardingReviewAffiliation')
            : lang('Dashboard.onboardingParishHelp'),
    ],
    'membership_status_set' => [
        'href'  => '#participation',
        'icon'  => 'bi-person-badge',
        'label' => lang('Dashboard.onboardingMembershipStatus'),
        'help'  => !empty($onboardingMilestones['membership_status_set'])
            ? lang('Dashboard.onboardingReviewMembership')
            : lang('Dashboard.onboardingMembershipHelp'),
    ],
    'family_linked' => [
        'href'  => $familyMilestoneHref,
        'icon'  => 'bi-house-heart',
        'label' => lang('Dashboard.onboardingFamilyLinked'),
        'help'  => !empty($onboardingMilestones['family_linked'])
            ? lang('Dashboard.onboardingReviewFamily')
            : lang('Dashboard.onboardingFamilyHelp'),
    ],
];
?>

<?= $this->include('MemberPortal\Views\partials/_personal_hub_nav') ?>

<div class="row g-4">
    <!-- Identity Card -->
    <div class="col-12">
        <div class="card">
            <div class="card-body">
                <div class="d-flex align-items-center gap-3 flex-wrap">
                    <div class="flex-shrink-0">
                        <?php $profilePicturePath = trim((string) ($profile['profile_picture'] ?? ''));
                        $profilePictureUrl = ($profilePicturePath !== '' && !empty($identity['user_id']))
                            ? base_url('media/profile-picture/' . (int) $identity['user_id'])
                            : '';
                        ?>
                        <?php if ($profilePictureUrl !== ''): ?>
                            <img src="<?= esc($profilePictureUrl) ?>" alt="" class="rounded-circle ui-avatar-64 object-fit-cover">
                        <?php else: ?>
                            <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center ui-avatar-64">
                                <i class="bi bi-person-fill fs-3" aria-hidden="true"></i>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="flex-grow-1">
                        <h4 class="mb-1"><?= esc($displayName) ?></h4>
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <span class="badge border border-<?= $memberStatusColor ?> text-<?= $memberStatusColor ?> fw-normal"><?= esc(ucfirst($membershipStatus)) ?></span>
                            <?php if ($isGoodStanding): ?>
                                <span class="badge border border-success text-success fw-normal"><?= lang('Dashboard.goodStanding') ?></span>
                            <?php endif; ?>
                            <?php if (!empty($parishName)): ?>
                                <small class="text-muted"><i class="bi bi-geo-alt" aria-hidden="true"></i> <?= esc($parishName) ?></small>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php if (!empty($can_edit_profile)): ?>
                        <div>
                            <a href="<?= esc(base_url('profile/edit') . '?return_to=' . rawurlencode('/me'), 'attr') ?>" class="btn btn-sm btn-outline-primary">
                                <i class="bi bi-pencil" aria-hidden="true"></i> <?= esc(lang('Profile.editProfile')) ?>
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Onboarding Milestones -->
    <?php if ($showOnboardingCard): ?>
        <div class="col-12">
            <div class="card onboarding-card">
                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h5 class="mb-0"><i class="bi bi-list-check" aria-hidden="true"></i> <?= esc(lang('Dashboard.myOnboarding')) ?></h5>
                    <span class="badge border border-primary text-primary fw-normal">
                        <?= esc(lang('Dashboard.onboardingProgress', [$completedMilestoneCount, count($onboardingMilestones)])) ?>
                    </span>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <?php foreach ($onboardingMilestoneMeta as $field => $milestone): ?>
                            <?php $done = (bool) ($onboardingMilestones[$field] ?? false); ?>
                            <div class="col-md-6 col-xl-3">
                                <a href="<?= esc($milestone['href'], 'attr') ?>" class="onboarding-milestone <?= $done ? 'is-complete' : '' ?>">
                                    <span class="onboarding-milestone-icon" aria-hidden="true">
                                        <i class="bi <?= $done ? 'bi-check-circle-fill' : esc($milestone['icon']) ?>"></i>
                                    </span>
                                    <span class="flex-grow-1 min-w-0">
                                        <span class="d-block fw-semibold small">
                                            <?= esc($milestone['label']) ?>
                                            <span class="visually-hidden"> — <?= esc(lang($done ? 'Dashboard.onboardingStateComplete' : 'Dashboard.onboardingStatePending')) ?></span>
                                        </span>
                                        <span class="d-block text-muted ui-fs-xs"><?= esc($milestone['help']) ?></span>
                                    </span>
                                    <i class="bi bi-chevron-right text-muted" aria-hidden="true"></i>
                                </a>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Participation Section -->
    <div class="col-12">
        <div class="personal-section-heading" id="participation">
            <div>
                <h2 class="h5 mb-1"><i class="bi bi-people" aria-hidden="true"></i> <?= esc(lang('Dashboard.sectionParticipation')) ?></h2>
                <p class="small text-muted mb-0"><?= esc(lang('Dashboard.sectionParticipationHelp')) ?></p>
            </div>
        </div>
    </div>
    <!-- Membership Status + Sacrament Flags -->
    <div class="col-md-6">
        <?php if (!empty($sacrament_discrepancies)): ?>
            <div class="alert alert-warning small mb-3" role="alert">
                <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
                <strong><?= lang('Dashboard.sacramentDiscrepancyHeading') ?? 'Sacrament data mismatch' ?></strong>
                <p class="mb-1"><?= lang('Dashboard.sacramentDiscrepancyIntro') ?? 'Your sacramental records disagree with the membership flags shown below:' ?></p>
                <ul class="mb-0">
                    <?php foreach ($sacrament_discrepancies as $d): ?>
                        <li><?= esc($d['message'] ?? '') ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
        <div class="card h-100">
            <div class="card-header">
                <h5 class="mb-0"><i class="bi bi-person-badge" aria-hidden="true"></i> <?= lang('Dashboard.myMembership') ?></h5>
            </div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="d-flex align-items-center gap-2">
                            <i class="bi bi-droplet-fill <?= $isBaptized ? 'text-primary' : 'text-muted' ?>" aria-hidden="true"></i>
                            <span><?= lang('Dashboard.sacramentBaptism') ?></span>
                            <?php if ($isBaptized): ?>
                                <i class="bi bi-check-circle-fill text-success ms-auto" aria-hidden="true"></i>
                            <?php else: ?>
                                <i class="bi bi-circle text-muted ms-auto" aria-hidden="true"></i>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="d-flex align-items-center gap-2">
                            <i class="bi bi-droplet-half <?= $isConfirmed ? 'text-primary' : 'text-muted' ?>" aria-hidden="true"></i>
                            <span><?= lang('Dashboard.sacramentConfirmation') ?></span>
                            <?php if ($isConfirmed): ?>
                                <i class="bi bi-check-circle-fill text-success ms-auto" aria-hidden="true"></i>
                            <?php else: ?>
                                <i class="bi bi-circle text-muted ms-auto" aria-hidden="true"></i>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="d-flex align-items-center gap-2">
                            <i class="bi bi-bread-slice <?= $isCommunicant ? 'text-primary' : 'text-muted' ?>" aria-hidden="true"></i>
                            <span><?= lang('Dashboard.sacramentCommunicant') ?></span>
                            <?php if ($isCommunicant): ?>
                                <i class="bi bi-check-circle-fill text-success ms-auto" aria-hidden="true"></i>
                            <?php else: ?>
                                <i class="bi bi-circle text-muted ms-auto" aria-hidden="true"></i>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <?php if (!empty($status_history)): ?>
                    <hr>
                    <h6 class="text-muted"><?= lang('Dashboard.statusHistory') ?></h6>
                    <div class="list-group list-group-flush ui-max-h-200px overflow-y-auto">
                        <?php foreach (array_slice($status_history, 0, 10) as $entry): ?>
                            <div class="list-group-item px-0 py-2">
                                <small class="text-muted d-block"><?= esc($formatLocalizedDate($entry['created_at'] ?? '', 'MMM d, y', $locale)) ?></small>
                                <span class="small"><?= esc(($entry['old_value'] ?? '-') . ' → ' . ($entry['new_value'] ?? '-')) ?></span>
                                <?php if (!empty($entry['reason'])): ?>
                                    <small class="text-muted d-block"><?= esc($entry['reason']) ?></small>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <hr>
                    <p class="text-muted small mb-0"><?= lang('Dashboard.noStatusHistory') ?></p>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Attendance Summary -->
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-header">
                <h5 class="mb-0"><i class="bi bi-calendar-check" aria-hidden="true"></i> <?= lang('Dashboard.myAttendance') ?></h5>
            </div>
            <div class="card-body">
                <div class="row text-center g-3 mb-3">
                    <div class="col-4">
                        <h3 class="mb-0 text-primary"><?= (int) ($attendance_summary['attended_count'] ?? 0) ?></h3>
                        <small class="text-muted"><?= lang('Dashboard.attendedServices') ?></small>
                    </div>
                    <div class="col-4">
                        <h3 class="mb-0"><?= (int) ($attendance_summary['total_services'] ?? 0) ?></h3>
                        <small class="text-muted"><?= lang('Dashboard.totalServices') ?></small>
                    </div>
                    <div class="col-4">
                        <h3 class="mb-0 text-success"><?= (int) ($attendance_summary['communion_count'] ?? 0) ?></h3>
                        <small class="text-muted"><?= lang('Dashboard.communions') ?></small>
                    </div>
                </div>
                <div class="progress mb-3 ui-h-8px">
                    <div class="progress-bar bg-primary" role="progressbar" data-progress-width="<?= min(100, $attendancePct) ?>" aria-valuenow="<?= $attendancePct ?>" aria-valuemin="0" aria-valuemax="100"></div>
                </div>
                <small class="text-muted d-block mb-2"><?= lang('Dashboard.attendanceRate', [$attendancePct]) ?></small>

                <?php if (!empty($attendance_recent)): ?>
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th scope="col"><?= lang('App.colDate') ?></th>
                                <th scope="col"><?= lang('Dashboard.colService') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach (array_slice($attendance_recent, 0, 5) as $record): ?>
                                <tr>
                                    <td><?= esc($formatLocalizedDate($record['service_date'] ?? '', 'MMM d, y', $locale)) ?></td>
                                    <td><?= esc($record['service'] ?? '-') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <div class="personal-empty-state">
                        <i class="bi bi-calendar-plus" aria-hidden="true"></i>
                        <p class="text-muted small mb-0"><?= esc(lang('Dashboard.noAttendanceRecords')) ?></p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- My Leadership Positions -->
    <div class="col-12">
        <div class="card h-100">
            <div class="card-header">
                <h5 class="mb-0"><i class="bi bi-award" aria-hidden="true"></i> <?= lang('Dashboard.myLeadership') ?></h5>
            </div>
            <div class="card-body">
                <?php if (!empty($leadership)): ?>
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <th scope="col"><?= lang('Dashboard.colTitle') ?></th>
                                    <th scope="col"><?= lang('Dashboard.colScope') ?></th>
                                    <th scope="col"><?= lang('Dashboard.colStatus') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($leadership as $pos): ?>
                                    <tr>
                                        <td><?= esc($pos['title'] ?? '') ?></td>
                                        <td>
                                            <?php
                                            $scopeName = $pos['parish_name'] ?? $pos['diocese_name'] ?? $pos['province_name'] ?? '';
                                            echo esc($scopeName ?: ucfirst($pos['scope_type'] ?? ''));
                                            ?>
                                        </td>
                                        <td>
                                            <?php if ((int) ($pos['active'] ?? 0) === 1): ?>
                                                <span class="badge border border-success text-success fw-normal"><?= lang('Dashboard.active') ?></span>
                                            <?php else: ?>
                                                <span class="badge border border-secondary text-secondary fw-normal"><?= lang('Dashboard.inactive') ?></span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="personal-empty-state">
                        <i class="bi bi-award" aria-hidden="true"></i>
                        <p class="text-muted small mb-0"><?= esc(lang('Dashboard.noLeadershipPositions')) ?></p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Giving Section -->
    <div class="col-12">
        <div class="personal-section-heading" id="giving">
            <div>
                <h2 class="h5 mb-1"><i class="bi bi-cash-coin" aria-hidden="true"></i> <?= esc(lang('Dashboard.sectionGiving')) ?></h2>
                <p class="small text-muted mb-0"><?= esc(lang('Dashboard.sectionGivingHelp')) ?></p>
            </div>
        </div>
    </div>
    <!-- My Pledges -->
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="mb-0"><i class="bi bi-cash-coin" aria-hidden="true"></i> <?= lang('Dashboard.myPledges') ?></h5>
                <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#selfPledgeModal">
                    <i class="bi bi-plus-circle" aria-hidden="true"></i> <?= esc(lang('Pledges.makePledge')) ?>
                </button>
            </div>
            <div class="card-body">
                <?php if (!empty($pledges)): ?>
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <th scope="col"><?= lang('Dashboard.colYear') ?></th>
                                    <th scope="col" class="text-end"><?= lang('Dashboard.colPledged') ?></th>
                                    <th scope="col" class="text-end"><?= lang('Dashboard.colFulfilled') ?></th>
                                    <th scope="col"><?= lang('Dashboard.colStatus') ?></th>
                                    <th scope="col" class="text-end"><?= lang('App.colActions') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($pledges as $pledge): ?>
                                    <tr>
                                        <td><?= (int) ($pledge['pledge_year'] ?? 0) ?></td>
                                        <td class="text-end"><?= esc($formatCurrency($pledge['pledged_amount'] ?? 0)) ?></td>
                                        <td class="text-end"><?= esc($formatCurrency($pledge['fulfilled_amount'] ?? 0)) ?></td>
                                        <td>
                                            <?php
                                            $statusColor = match ($pledge['fulfillment_status'] ?? '') {
                                                'fulfilled' => 'success',
                                                'partial'   => 'warning',
                                                'pledged'   => 'info',
                                                'cancelled' => 'danger',
                                                default     => 'secondary',
                                            };
                                            ?>
                                            <span class="badge border border-<?= $statusColor ?> text-<?= $statusColor ?> fw-normal"><?= esc(ucfirst($pledge['fulfillment_status'] ?? '')) ?></span>
                                        </td>
                                        <td class="text-end">
                                            <?php if (($pledge['fulfillment_status'] ?? '') !== 'cancelled' && (int) ($pledge['pledge_year'] ?? 0) >= (int) date('Y')): ?>
                                                <button type="button" class="btn btn-outline-secondary btn-sm edit-pledge-btn"
                                                    data-bs-toggle="modal"
                                                    data-bs-target="#selfPledgeModal"
                                                    data-year="<?= (int) ($pledge['pledge_year'] ?? 0) ?>"
                                                    data-amount="<?= esc($pledge['pledged_amount'] ?? '') ?>"
                                                    data-notes="<?= esc($pledge['notes'] ?? '') ?>"
                                                    title="<?= esc(lang('Pledges.edit')) ?>">
                                                    <i class="bi bi-pencil" aria-hidden="true"></i>
                                                </button>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="personal-empty-state">
                        <i class="bi bi-cash-coin" aria-hidden="true"></i>
                        <div>
                            <p class="text-muted small mb-2"><?= esc(lang('Dashboard.noPledges')) ?></p>
                            <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#selfPledgeModal">
                                <i class="bi bi-plus-circle" aria-hidden="true"></i> <?= esc(lang('Pledges.makePledge')) ?>
                            </button>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- My Giving History -->
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="mb-0"><i class="bi bi-receipt" aria-hidden="true"></i> <?= lang('Dashboard.myGiving') ?></h5>
                <?php if (!empty($donations)): ?>
                    <?php
                    $givingYears = [];
                    foreach ($donations as $d) {
                        if (!empty($d['date'])) {
                            $yr = (int) date('Y', strtotime($d['date']));
                            if ($yr > 0) {
                                $givingYears[$yr] = $yr;
                            }
                        }
                    }
                    rsort($givingYears);
                    if (!in_array((int) date('Y'), $givingYears, true)) {
                        array_unshift($givingYears, (int) date('Y'));
                    }
                    ?>
                    <?php if (count($givingYears) > 1): ?>
                        <div class="dropdown">
                            <button class="btn btn-outline-primary btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                <i class="bi bi-download" aria-hidden="true"></i> <?= lang('Dashboard.downloadStatement') ?>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                <?php foreach ($givingYears as $yr): ?>
                                    <li>
                                        <a class="dropdown-item" href="<?= esc(base_url('me/statement?year=' . $yr), 'attr') ?>">
                                            <?= esc($yr) ?> <?= lang('Dashboard.annualStatement') ?>
                                        </a>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php else: ?>
                        <a href="<?= esc(base_url('me/statement'), 'attr') ?>" class="btn btn-outline-primary btn-sm">
                            <i class="bi bi-download" aria-hidden="true"></i> <?= lang('Dashboard.downloadStatement') ?>
                        </a>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if (!empty($donations)): ?>
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <th scope="col"><?= lang('App.colDate') ?></th>
                                    <th scope="col" class="text-end"><?= lang('Dashboard.colAmount') ?></th>
                                    <th scope="col"><?= lang('Dashboard.colFund') ?></th>
                                    <th scope="col" class="text-end"><?= lang('Dashboard.colReceipt') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach (array_slice($donations, 0, 10) as $donation): ?>
                                    <tr>
                                        <td><?= esc($formatLocalizedDate($donation['date'] ?? '', 'MMM d, y', $locale)) ?></td>
                                        <td class="text-end"><?= esc($formatCurrency($donation['amount'] ?? 0)) ?></td>
                                        <td><?= esc($donation['fund_name'] ?? '-') ?></td>
                                        <td class="text-end">
                                            <?php if (!empty($donation['receipt_number'])): ?>
                                                <a href="<?= esc(base_url('me/receipt/' . (int) $donation['id']), 'attr') ?>" class="badge border border-primary text-primary fw-normal text-decoration-none" title="<?= esc($donation['receipt_number']) ?>">
                                                    <i class="bi bi-receipt" aria-hidden="true"></i> <?= esc($donation['receipt_number']) ?>
                                                </a>
                                            <?php else: ?>
                                                <span class="text-muted small">-</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="personal-empty-state">
                        <i class="bi bi-receipt" aria-hidden="true"></i>
                        <div>
                            <p class="text-muted small mb-2"><?= esc(lang('Dashboard.noDonations')) ?></p>
                            <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#selfPledgeModal">
                                <i class="bi bi-plus-circle" aria-hidden="true"></i> <?= esc(lang('Pledges.makePledge')) ?>
                            </button>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Family Section -->
    <div class="col-12">
        <div class="personal-section-heading" id="family">
            <div>
                <h2 class="h5 mb-1"><i class="bi bi-house-heart" aria-hidden="true"></i> <?= esc(lang('Dashboard.sectionFamily')) ?></h2>
                <p class="small text-muted mb-0"><?= esc(lang('Dashboard.sectionFamilyHelp')) ?></p>
            </div>
        </div>
    </div>
    <!-- My Family -->
    <div class="col-12">
        <div class="card h-100">
            <div class="card-header">
                <h5 class="mb-0"><i class="bi bi-house-heart" aria-hidden="true"></i> <?= lang('Dashboard.myFamily') ?></h5>
            </div>
            <div class="card-body">
                <?php if (!empty($family)): ?>
                    <h6><?= esc($family['family_name'] ?? '') ?></h6>
                    <?php if (!empty($family_members)): ?>
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <th scope="col"><?= lang('Dashboard.colName') ?></th>
                                    <th scope="col"><?= lang('Dashboard.colRelationship') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($family_members as $member): ?>
                                    <tr>
                                        <td><?= esc(trim(($member['first_name'] ?? '') . ' ' . ($member['last_name'] ?? '')) ?: '-') ?></td>
                                        <td><?= esc($member['relationship'] ?? '-') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <div class="personal-empty-state">
                            <i class="bi bi-people" aria-hidden="true"></i>
                            <div>
                                <p class="text-muted small mb-2"><?= esc(lang('Dashboard.noFamilyMembers')) ?></p>
                                <?php if ($canViewFamily): ?>
                                    <a href="<?= esc(base_url('families'), 'attr') ?>" class="btn btn-outline-primary btn-sm">
                                        <i class="bi bi-house-heart" aria-hidden="true"></i> <?= esc($familyActionLabel) ?>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="personal-empty-state">
                        <i class="bi bi-house-heart" aria-hidden="true"></i>
                        <div>
                            <p class="text-muted small mb-2"><?= esc(lang('Dashboard.noFamilyAssigned')) ?></p>
                            <?php if ($canViewFamily): ?>
                                <a href="<?= esc(base_url('families'), 'attr') ?>" class="btn btn-outline-primary btn-sm">
                                    <i class="bi bi-house-heart" aria-hidden="true"></i> <?= esc($familyActionLabel) ?>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Sacraments Section -->
    <div class="col-12">
        <div class="personal-section-heading" id="sacraments">
            <div>
                <h2 class="h5 mb-1"><i class="bi bi-bible" aria-hidden="true"></i> <?= esc(lang('Dashboard.sectionSacraments')) ?></h2>
                <p class="small text-muted mb-0"><?= esc(lang('Dashboard.sectionSacramentsHelp')) ?></p>
            </div>
        </div>
    </div>
    <!-- My Sacraments -->
    <div class="col-12">
        <div class="card h-100">
            <div class="card-header">
                <h5 class="mb-0"><i class="bi bi-bible" aria-hidden="true"></i> <?= lang('Dashboard.mySacraments') ?></h5>
            </div>
            <div class="card-body">
                <?php if (!empty($sacraments)): ?>
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <th scope="col"><?= lang('Dashboard.colSacrament') ?></th>
                                    <th scope="col"><?= lang('App.colDate') ?></th>
                                    <th scope="col"><?= lang('Dashboard.colOfficiant') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($sacraments as $record): ?>
                                    <tr>
                                        <td><?= esc(ucfirst((string) ($record['sacrament_type'] ?? ''))) ?></td>
                                        <td><?= esc($formatLocalizedDate($record['sacrament_date'] ?? '', 'MMM d, y', $locale)) ?></td>
                                        <td><?= esc(trim(($record['officiant_first_name'] ?? '') . ' ' . ($record['officiant_last_name'] ?? '')) ?: '-') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="personal-empty-state">
                        <i class="bi bi-bible" aria-hidden="true"></i>
                        <p class="text-muted small mb-0"><?= esc(lang('Dashboard.noSacramentRecords')) ?></p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('modals') ?>
<?= view('MemberPortal\Views\MyDashboard\_pledge_modal') ?>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script {csp-script-nonce}>
document.addEventListener('DOMContentLoaded', function () {
    const pledgeModal = document.getElementById('selfPledgeModal');
    if (!pledgeModal) return;

    const modalTitle = document.getElementById('pledgeModalTitleText');
    const submitBtnText = document.getElementById('selfPledgeSubmitText');
    const yearSelect = document.getElementById('self_pledge_year');
    const amountInput = document.getElementById('self_pledged_amount');
    const notesInput = document.getElementById('self_pledge_notes');
    const alertBox = document.getElementById('selfPledgeAlert');

    pledgeModal.addEventListener('show.bs.modal', function (event) {
        const trigger = event.relatedTarget;
        if (alertBox) {
            alertBox.classList.add('d-none');
            alertBox.textContent = '';
        }

        if (trigger && trigger.classList.contains('edit-pledge-btn')) {
            const year = trigger.getAttribute('data-year');
            const amount = trigger.getAttribute('data-amount');
            const notes = trigger.getAttribute('data-notes') || '';

            if (modalTitle) modalTitle.textContent = <?= json_encode(lang('Pledges.editPledge')) ?>;
            if (submitBtnText) submitBtnText.textContent = <?= json_encode(lang('Pledges.savePledge')) ?>;
            if (yearSelect) {
                if (!yearSelect.querySelector('option[value="' + year + '"]')) {
                    const opt = document.createElement('option');
                    opt.value = year;
                    opt.textContent = year;
                    yearSelect.appendChild(opt);
                }
                yearSelect.value = year;
                yearSelect.disabled = true;
                let hiddenYear = document.getElementById('self_pledge_year_hidden');
                if (!hiddenYear) {
                    hiddenYear = document.createElement('input');
                    hiddenYear.type = 'hidden';
                    hiddenYear.name = 'pledge_year';
                    hiddenYear.id = 'self_pledge_year_hidden';
                    yearSelect.parentNode.appendChild(hiddenYear);
                }
                hiddenYear.value = year;
            }
            if (amountInput) amountInput.value = amount;
            if (notesInput) notesInput.value = notes;
        } else {
            if (modalTitle) modalTitle.textContent = <?= json_encode(lang('Pledges.pledgeModalTitle')) ?>;
            if (submitBtnText) submitBtnText.textContent = <?= json_encode(lang('Pledges.submitPledge')) ?>;
            if (yearSelect) {
                yearSelect.disabled = false;
                const hiddenYear = document.getElementById('self_pledge_year_hidden');
                if (hiddenYear) hiddenYear.remove();
            }
            if (amountInput) amountInput.value = '';
            if (notesInput) notesInput.value = '';
        }
    });
});
</script>
<?= $this->endSection() ?>

