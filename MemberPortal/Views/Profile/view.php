<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('MemberPortal\\Views\\Profile\\_tokens') ?>

<?php
$locale = service('request')->getLocale() ?: config('App')->defaultLocale;
$isElevatedAdmin = $isElevatedAdmin ?? false;
$isClergy = $isClergy ?? false;
// Controller-computed: clergy hold no profile.parish_id by design, so the
// awaiting state comes from canonical office data, not the parish mirror.
$isClergyAwaitingAppointment = $isClergyAwaitingAppointment ?? ($isClergy && empty($profile['parish_id']));
$isClergyWithoutParish = $isClergy && empty($profile['parish_id']);
$adminScope = $adminScope ?? null;
// Elevated admins (system/province/diocese) are not tied to a single parish by
// design, so their real affiliation status should be shown as-is rather than
// being forced to "pending" just because parish_id is empty.
$membershipStatus = $isElevatedAdmin
    ? (string) ($profile['membership_status'] ?? 'member')
    : (!empty($profile['parish_id']) ? (string) ($profile['membership_status'] ?? 'pending') : 'pending');
$profilePicturePath = trim((string) ($profile['profile_picture'] ?? ''));
$profilePictureUrl = ($profilePicturePath !== '' && !empty($user->id))
    ? base_url('media/profile-picture/' . (int) $user->id)
    : '';
$completionPct = (int) ($completionPct ?? 0);
$parishAffiliation = $parishAffiliation ?? ['province' => '', 'diocese' => '', 'parish' => ''];

$formatLocalizedDate = static function (?string $value, string $pattern, string $locale): string {
    if ($value === null || trim($value) === '' || $value === '0000-00-00') {
        return '-';
    }

    $timestamp = strtotime($value);
    if ($timestamp === false) {
        return (string) $value;
    }

    if (class_exists(\IntlDateFormatter::class)) {
        $formatter = new \IntlDateFormatter(
            $locale,
            \IntlDateFormatter::MEDIUM,
            \IntlDateFormatter::SHORT,
            date_default_timezone_get()
        );
        $formatter->setPattern($pattern);
        $formatted = $formatter->format($timestamp);
        if (is_string($formatted) && $formatted !== '') {
            return $formatted;
        }
    }

    return date('Y-m-d H:i', $timestamp);
};

$memberStatusColor = match ($membershipStatus) {
    'member' => 'success',
    'regular_attender' => 'primary',
    'visitor' => 'info',
    'pending' => 'warning',
    'deceased' => 'dark',
    default => 'secondary'
};

// One badge rule for the header and both tab panes: awaiting clerics see the
// appointment notice, appointed clerics without a parish mirror see a neutral
// Clergy badge, and everyone else sees their membership status.
if ($isClergyAwaitingAppointment) {
    $statusBadgeColor = 'info';
    $statusBadgeLabel = lang('ClergyPortal.awaitingAppointmentTitle');
} elseif ($isClergyWithoutParish) {
    $statusBadgeColor = 'secondary';
    $statusBadgeLabel = lang('Leadership.roleCategoryClergy');
} else {
    $statusBadgeColor = $memberStatusColor;
    $statusBadgeLabel = lang('Profile.status' . ucfirst($membershipStatus));
}

$completionColor = match (true) {
    $completionPct >= 80 => 'success',
    $completionPct >= 50 => 'warning',
    default => 'danger'
};

$displayName = trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''));
if ($displayName === '') {
    $displayName = $user->username ?? $user->email ?? 'User';
}

$hasAffiliation = !empty($parishAffiliation['province']) || !empty($parishAffiliation['diocese']) || !empty($parishAffiliation['parish']);
$hasAdminScope = $isElevatedAdmin && !empty($adminScope['name']);
$securityStatus = array_merge([
    'trusted_device_count' => 0,
    'current_device_trusted' => false,
], is_array($securityStatus ?? null) ? $securityStatus : []);
$currentDeviceBadgeColor = !empty($securityStatus['current_device_trusted']) ? 'success' : 'warning';

$defaultCompletionChecklist = [
    'name' => false,
    'phone' => false,
    'address' => false,
    'birth_date' => false,
    'spiritual_gifts' => false,
    'profile_picture' => false,
];
$completionChecklist = array_intersect_key(
    array_merge($defaultCompletionChecklist, is_array($completionChecklist ?? null) ? $completionChecklist : []),
    $defaultCompletionChecklist
);
$completedChecklistCount = count(array_filter($completionChecklist));
$canEditProfile = !empty($can_edit_profile);
$canViewParishLife = !empty($can_access_my_dashboard) && !empty($show_parish_life_nav);
$profileEditReturnUrl = base_url('profile/edit') . '?return_to=' . rawurlencode('/profile');
$sacramentalRecordsUrl = base_url('me') . '#sacraments';
$hasHomeParish = isset($hasHomeParish) ? (bool) $hasHomeParish : !empty($profile['parish_id']);
$baptismRecordStatus = is_array($baptismRecordStatus ?? null) ? $baptismRecordStatus : [];
$hasCanonicalBaptismRecord = !empty($baptismRecordStatus['is_recorded']);
$baptismIndicatorBadgeColor = $hasCanonicalBaptismRecord ? 'success' : 'secondary';
$baptismDisplayDate = trim((string) ($baptismRecordStatus['baptism_date'] ?? ''));
if ($baptismDisplayDate === '' || $baptismDisplayDate === '0000-00-00') {
    $baptismDisplayDate = trim((string) ($profile['baptism_date'] ?? ''));
}
$completionChecklistMeta = [
    'name' => ['label' => lang('Profile.checklistName'), 'icon' => 'bi-person', 'section' => 'profile-edit-personal'],
    'phone' => ['label' => lang('Profile.checklistPhone'), 'icon' => 'bi-telephone', 'section' => 'profile-edit-contact'],
    'address' => ['label' => lang('Profile.checklistAddress'), 'icon' => 'bi-geo-alt', 'section' => 'profile-edit-contact'],
    'birth_date' => ['label' => lang('Profile.checklistBirthDate'), 'icon' => 'bi-calendar-event', 'section' => 'profile-edit-personal'],
    'spiritual_gifts' => ['label' => lang('Profile.checklistSpiritualGifts'), 'icon' => 'bi-gift', 'section' => 'profile-edit-spiritual'],
    'profile_picture' => ['label' => lang('Profile.checklistProfilePicture'), 'icon' => 'bi-camera', 'section' => 'profile-edit-picture'],
];
?>

<?= $this->include('MemberPortal\Views\partials/_personal_hub_nav') ?>

<div class="profile-page">

    <!-- Profile Header Card -->
    <div class="card profile-header-card mb-3">
        <div class="card-body">
            <div class="d-flex flex-column flex-md-row align-items-center gap-3">
                <div class="flex-shrink-0">
                    <?php if ($profilePictureUrl !== ''): ?>
                        <img src="<?= esc($profilePictureUrl, 'attr') ?>"
                            alt="<?= esc(lang('Profile.profilePicture'), 'attr') ?>"
                            class="profile-avatar"
                            data-img-fallback="next">
                    <?php endif; ?>
                    <div class="profile-avatar-wrap <?= $profilePictureUrl !== '' ? 'd-none' : '' ?>">
                        <i class="bi bi-person-circle profile-avatar-placeholder" aria-hidden="true"></i>
                    </div>
                </div>
                <div class="flex-grow-1 text-center text-md-start">
                    <h3 class="mb-1"><?= esc($displayName) ?></h3>
                    <p class="text-muted mb-2"><?= esc($user->email) ?></p>
                    <span class="badge border border-<?= $statusBadgeColor ?> text-<?= $statusBadgeColor ?> fw-normal">
                        <?= esc($statusBadgeLabel) ?>
                    </span>
                </div>
                <div class="flex-shrink-0 text-center ui-min-w-160px">
                    <div class="completion-pct text-<?= $completionColor ?>"><?= $completionPct ?>%</div>
                    <div class="text-muted small mb-2"><?= esc(lang('Profile.profileCompletion')) ?></div>
                    <div class="completion-bar">
                        <div class="completion-bar-fill bg-<?= $completionColor ?>" data-progress-width="<?= $completionPct ?>"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Action Bar -->
    <div class="d-flex justify-content-start align-items-center mb-3 flex-wrap gap-2">
        <div class="d-flex gap-2">
            <?php if (!$hasHomeParish && !$isElevatedAdmin && !$isClergy): ?>
                <?php if (($registrationStatus ?? '') === 'pending_review'): ?>
                    <button type="button" class="btn btn-outline-warning" disabled>
                        <i class="bi bi-hourglass-split" aria-hidden="true"></i> <?= esc(lang('Profile.joinParishPendingApproval')) ?>
                    </button>
                <?php else: ?>
                    <a href="<?= esc(base_url('profile/join-parish'), 'attr') ?>" class="btn btn-outline-success">
                        <i class="bi bi-building-add" aria-hidden="true"></i> <?= esc(lang('Profile.joinParishTitle')) ?>
                    </a>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($canEditProfile): ?>
                <a href="<?= esc($profileEditReturnUrl, 'attr') ?>" class="btn btn-outline-primary">
                    <i class="bi bi-pencil" aria-hidden="true"></i> <?= esc(lang('Profile.editProfile')) ?>
                </a>
            <?php endif; ?>
        </div>
    </div>

    <!-- Tab Navigation -->
    <ul class="nav nav-tabs profile-tabs mb-0" id="profileTabPanes" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active" id="overview-tab" data-bs-toggle="tab" data-bs-target="#overview-pane" type="button" role="tab" aria-selected="true">
                <i class="bi bi-grid-3x3-gap" aria-hidden="true"></i> <?= esc(lang('Profile.tabOverview')) ?>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="personal-tab" data-bs-toggle="tab" data-bs-target="#personal-pane" type="button" role="tab">
                <i class="bi bi-person" aria-hidden="true"></i> <?= esc(lang('Profile.tabPersonal')) ?>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="contact-tab" data-bs-toggle="tab" data-bs-target="#contact-pane" type="button" role="tab">
                <i class="bi bi-telephone" aria-hidden="true"></i> <?= esc(lang('Profile.tabContact')) ?>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="spiritual-tab" data-bs-toggle="tab" data-bs-target="#spiritual-pane" type="button" role="tab">
                <i class="bi bi-heart" aria-hidden="true"></i> <?= esc(lang('Profile.tabSpiritual')) ?>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="account-tab" data-bs-toggle="tab" data-bs-target="#account-pane" type="button" role="tab">
                <i class="bi bi-gear" aria-hidden="true"></i> <?= esc(lang('Profile.tabAccount')) ?>
            </button>
        </li>
    </ul>

    <!-- Tab Content -->
    <div class="tab-content" id="profileTabContent">

        <!-- Overview Tab -->
        <div class="tab-pane fade show active" id="overview-pane" role="tabpanel">
            <div class="row g-3">
                <div class="col-lg-7">
                    <div class="card h-100">
                        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <h5 class="mb-0"><i class="bi bi-list-check" aria-hidden="true"></i> <?= esc(lang('Profile.overviewChecklistTitle')) ?></h5>
                            <span class="badge border border-primary text-primary fw-normal">
                                <?= esc(lang('Profile.overviewChecklistProgress', [$completedChecklistCount, count($completionChecklist)])) ?>
                            </span>
                        </div>
                        <div class="card-body">
                            <p class="small text-muted"><?= esc(lang('Profile.overviewChecklistHelp')) ?></p>
                            <div class="row g-2">
                                <?php foreach ($completionChecklistMeta as $checklistKey => $item): ?>
                                    <?php $itemComplete = !empty($completionChecklist[$checklistKey]); ?>
                                    <div class="col-md-6">
                                        <a <?= $canEditProfile ? 'href="' . esc($profileEditReturnUrl . '#' . $item['section'], 'attr') . '"' : 'aria-disabled="true"' ?>
                                            class="profile-checklist-item <?= $itemComplete ? 'is-complete' : '' ?> <?= $canEditProfile ? '' : 'disabled' ?>">
                                            <span class="profile-checklist-icon" aria-hidden="true">
                                                <i class="bi <?= $itemComplete ? 'bi-check-circle-fill' : esc($item['icon']) ?>"></i>
                                            </span>
                                            <span class="flex-grow-1 min-w-0">
                                                <span class="d-block fw-semibold small">
                                                    <?= esc($item['label']) ?>
                                                    <span class="visually-hidden"> — <?= esc(lang($itemComplete ? 'Profile.checklistStateComplete' : 'Profile.checklistStateMissing')) ?></span>
                                                </span>
                                                <span class="d-block ui-fs-xs <?= $itemComplete ? 'text-success' : 'text-muted' ?>">
                                                    <?= esc(lang($itemComplete ? 'Profile.checklistStateComplete' : 'Profile.checklistStateMissing')) ?>
                                                </span>
                                            </span>
                                            <?php if ($canEditProfile): ?>
                                                <i class="bi bi-chevron-right text-muted" aria-hidden="true"></i>
                                            <?php endif; ?>
                                        </a>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <?php if ($completedChecklistCount === count($completionChecklist)): ?>
                                <div class="personal-empty-state mt-3">
                                    <i class="bi bi-check-circle" aria-hidden="true"></i>
                                    <div>
                                        <div class="fw-semibold small"><?= esc(lang('Profile.overviewCompleteTitle')) ?></div>
                                        <div class="small text-muted"><?= esc(lang('Profile.overviewCompleteHelp')) ?></div>
                                    </div>
                                </div>
                            <?php endif; ?>
                            <div class="profile-parish-record-indicator border-top pt-3 mt-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <div class="d-flex align-items-center gap-2">
                                    <i class="bi bi-droplet text-muted" aria-hidden="true"></i>
                                    <div>
                                        <div class="small fw-semibold"><?= esc(lang('Profile.parishSacramentalRecordLabel')) ?></div>
                                        <span class="badge border border-<?= $baptismIndicatorBadgeColor ?> text-<?= $baptismIndicatorBadgeColor ?> fw-normal">
                                            <?= esc(lang($hasCanonicalBaptismRecord ? 'Profile.baptismRecordedByParish' : 'Profile.baptismNotRecordedYet')) ?>
                                        </span>
                                    </div>
                                </div>
                                <?php if ($canViewParishLife): ?>
                                    <a href="<?= esc($sacramentalRecordsUrl, 'attr') ?>" class="btn btn-outline-secondary btn-sm">
                                        <i class="bi bi-journal-bookmark" aria-hidden="true"></i> <?= esc(lang('Profile.viewSacramentalRecords')) ?>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-5">
                    <div class="card h-100">
                        <div class="card-header">
                            <h5 class="mb-0"><i class="bi bi-signpost-2" aria-hidden="true"></i> <?= esc(lang('Profile.overviewNextSteps')) ?></h5>
                        </div>
                        <div class="card-body">
                            <div class="d-grid gap-2 mb-3">
                                <?php if ($canViewParishLife): ?>
                                    <a href="<?= esc(base_url('me'), 'attr') ?>" class="btn btn-outline-primary btn-sm text-start">
                                        <i class="bi bi-house-heart" aria-hidden="true"></i> <?= esc(lang('Profile.viewParishParticipation')) ?>
                                    </a>
                                <?php endif; ?>
                                <?php if ($canEditProfile): ?>
                                    <a href="<?= esc($profileEditReturnUrl . '#profile-edit-contact', 'attr') ?>" class="btn btn-outline-secondary btn-sm text-start">
                                        <i class="bi bi-pencil" aria-hidden="true"></i> <?= esc(lang('Profile.updateContactInformation')) ?>
                                    </a>
                                <?php endif; ?>
                                <a href="<?= esc(base_url('session/devices'), 'attr') ?>" class="btn btn-outline-secondary btn-sm text-start">
                                    <i class="bi bi-shield-lock" aria-hidden="true"></i> <?= esc(lang('Auth.manageTrustedDevices')) ?>
                                </a>
                                <?php if (!$hasHomeParish && !$isElevatedAdmin && !$isClergy && ($registrationStatus ?? '') !== 'pending_review'): ?>
                                    <a href="<?= esc(base_url('profile/join-parish'), 'attr') ?>" class="btn btn-outline-success btn-sm text-start">
                                        <i class="bi bi-building-add" aria-hidden="true"></i> <?= esc(lang('Profile.joinParishTitle')) ?>
                                    </a>
                                <?php endif; ?>
                            </div>

                            <h6 class="text-muted text-uppercase ui-fs-xs fw-semibold"><?= esc(lang('Profile.parishAffiliation')) ?></h6>
                            <?php if ($hasAdminScope): ?>
                                <dl class="row affiliation-list mb-3">
                                    <dt class="col-sm-4"><?= esc(lang('Profile.adminScopeLabel')) ?></dt>
                                    <dd class="col-sm-8"><?= esc($adminScope['name']) ?></dd>
                                    <?php if (!empty($parishAffiliation['parish'])): ?>
                                        <dt class="col-sm-4"><?= esc(lang('Profile.primaryParish')) ?></dt>
                                        <dd class="col-sm-8"><?= esc($parishAffiliation['parish']) ?></dd>
                                    <?php endif; ?>
                                </dl>
                            <?php elseif ($hasAffiliation): ?>
                                <dl class="row affiliation-list mb-3">
                                    <dt class="col-sm-4"><?= esc(lang('Profile.province')) ?></dt>
                                    <dd class="col-sm-8"><?= esc($parishAffiliation['province'] ?: '-') ?></dd>
                                    <dt class="col-sm-4"><?= esc(lang('Profile.diocese')) ?></dt>
                                    <dd class="col-sm-8"><?= esc($parishAffiliation['diocese'] ?: '-') ?></dd>
                                    <dt class="col-sm-4"><?= esc(lang('Profile.parish')) ?></dt>
                                    <dd class="col-sm-8"><?= esc($parishAffiliation['parish'] ?: '-') ?></dd>
                                </dl>
                            <?php else: ?>
                                <p class="text-muted small"><i class="bi bi-info-circle" aria-hidden="true"></i> <?= esc(lang('Profile.noAffiliation')) ?></p>
                            <?php endif; ?>

                            <h6 class="text-muted text-uppercase ui-fs-xs fw-semibold"><?= esc(lang('Profile.otherParishes')) ?></h6>
                            <?php
                            $secondaryAffiliations = array_values(array_filter(
                                is_array($otherAffiliations ?? null) ? $otherAffiliations : [],
                                static fn(array $affiliation): bool => empty($affiliation['is_primary'])
                            ));
                            ?>
                            <?php if ($secondaryAffiliations !== []): ?>
                                <ul class="list-group list-group-flush">
                                    <?php foreach ($secondaryAffiliations as $affiliation): ?>
                                        <?php
                                        $affStatus = (string) ($affiliation['membership_status'] ?? 'regular_attender');
                                        $affStatusColor = match ($affStatus) {
                                            'member' => 'success',
                                            'regular_attender' => 'primary',
                                            'visitor' => 'info',
                                            'deceased' => 'dark',
                                            default => 'secondary'
                                        };
                                        ?>
                                        <li class="list-group-item px-0 d-flex justify-content-between align-items-center gap-2">
                                            <span class="min-w-0 text-truncate"><?= esc($affiliation['parish_name'] ?? '-') ?></span>
                                            <span class="badge border border-<?= $affStatusColor ?> text-<?= $affStatusColor ?> fw-normal">
                                                <?= esc(lang('Profile.status' . ucfirst($affStatus))) ?>
                                            </span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else: ?>
                                <p class="text-muted small mb-0"><?= esc(lang('Profile.noOtherParishes')) ?></p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Personal Tab -->
        <div class="tab-pane fade" id="personal-pane" role="tabpanel">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><?= esc(lang('Profile.sectionPersonal')) ?></h5>
                </div>
                <div class="card-body">
                    <ul class="list-group list-group-flush">
                        <li class="list-group-item px-0">
                            <div class="text-muted small"><?= esc(lang('Profile.firstName')) ?></div>
                            <div><?= esc($profile['first_name'] ?? '-') ?></div>
                        </li>
                        <li class="list-group-item px-0">
                            <div class="text-muted small"><?= esc(lang('Profile.middleName')) ?></div>
                            <div><?= esc($profile['middle_name'] ?? '-') ?></div>
                        </li>
                        <li class="list-group-item px-0">
                            <div class="text-muted small"><?= esc(lang('Profile.lastName')) ?></div>
                            <div><?= esc($profile['last_name'] ?? '-') ?></div>
                        </li>
                        <li class="list-group-item px-0">
                            <div class="text-muted small"><?= esc(lang('Profile.membershipStatus')) ?></div>
                            <div>
                                <span class="badge border border-<?= $statusBadgeColor ?> text-<?= $statusBadgeColor ?> fw-normal">
                                    <?= esc($statusBadgeLabel) ?>
                                </span>
                            </div>
                        </li>
                        <li class="list-group-item px-0">
                            <div class="text-muted small"><?= esc(lang('Profile.birthDate')) ?></div>
                            <div>
                                <?php if (!empty($profile['birth_date']) && $profile['birth_date'] !== '0000-00-00'): ?>
                                    <?= esc($formatLocalizedDate((string) ($profile['birth_date'] ?? ''), 'MMMM d, y', $locale)) ?>
                                <?php else: ?>
                                    <span class="text-muted">-</span>
                                <?php endif; ?>
                            </div>
                        </li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Contact Tab -->
        <div class="tab-pane fade" id="contact-pane" role="tabpanel">
            <?php
            $countryOptions = \App\Libraries\AddressHelper::countryOptions();
            $countryName = $countryOptions[$profile['country'] ?? ''] ?? ($profile['country'] ?? '');
            ?>
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><?= esc(lang('Profile.sectionContact')) ?></h5>
                </div>
                <div class="card-body">
                    <ul class="list-group list-group-flush">
                        <li class="list-group-item px-0">
                            <div class="text-muted small"><i class="bi bi-telephone" aria-hidden="true"></i> <?= esc(lang('Profile.phone')) ?></div>
                            <div><?= esc(\App\Libraries\PhoneHelper::display($profile['phone'] ?? null) ?: '-') ?></div>
                        </li>
                        <li class="list-group-item px-0">
                            <div class="text-muted small"><?= esc(lang('Profile.language')) ?></div>
                            <div>
                                <?php $profileLocale = strtolower((string) ($profile['locale'] ?? 'en')); ?>
                                <?= esc(match ($profileLocale) {
                                    'es' => lang('Profile.localeEs'),
                                    'fr' => lang('Profile.localeFr'),
                                    default => lang('Profile.localeEn'),
                                }) ?>
                            </div>
                        </li>
                        <li class="list-group-item px-0">
                            <div class="text-muted small"><?= esc(lang('Profile.country')) ?></div>
                            <div><?= esc($countryName ?: '-') ?></div>
                        </li>
                        <li class="list-group-item px-0">
                            <div class="text-muted small"><?= esc(lang('Profile.address')) ?></div>
                            <div><?= esc($profile['address'] ?: '-') ?></div>
                        </li>
                        <li class="list-group-item px-0">
                            <div class="text-muted small"><?= esc(lang('Profile.addressLine2')) ?></div>
                            <div><?= esc(($profile['address_line_2'] ?? '') ?: '-') ?></div>
                        </li>
                        <li class="list-group-item px-0">
                            <div class="text-muted small"><?= esc(lang('Profile.city')) ?></div>
                            <div><?= esc($profile['city'] ?: '-') ?></div>
                        </li>
                        <li class="list-group-item px-0">
                            <div class="text-muted small"><?= esc(lang('Profile.state')) ?></div>
                            <div><?= esc($profile['state'] ?: '-') ?></div>
                        </li>
                        <li class="list-group-item px-0">
                            <div class="text-muted small"><?= esc(lang('Profile.zip')) ?></div>
                            <div><?= esc($profile['zip'] ?: '-') ?></div>
                        </li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Spiritual Tab -->
        <div class="tab-pane fade" id="spiritual-pane" role="tabpanel">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><?= esc(lang('Profile.spiritualInformation')) ?></h5>
                </div>
                <div class="card-body">
                    <ul class="list-group list-group-flush">
                        <li class="list-group-item px-0">
                            <div class="text-muted small"><?= esc(lang('Profile.spiritualGifts')) ?></div>
                            <div><?= esc($profile['spiritual_gifts'] ?? '-') ?></div>
                        </li>
                        <li class="list-group-item px-0">
                            <div class="text-muted small"><?= esc(lang('Profile.baptismDate')) ?></div>
                            <div>
                                <?php if ($baptismDisplayDate !== '' && $baptismDisplayDate !== '0000-00-00'): ?>
                                    <?= esc($formatLocalizedDate($baptismDisplayDate, 'MMMM d, y', $locale)) ?>
                                <?php elseif ($hasCanonicalBaptismRecord): ?>
                                    <?= esc(lang('Profile.baptismRecordedByParish')) ?>
                                <?php else: ?>
                                    <span class="text-muted">-</span>
                                <?php endif; ?>
                            </div>
                        </li>
                    </ul>
                    <div class="personal-empty-state mt-3">
                        <i class="bi bi-journal-bookmark" aria-hidden="true"></i>
                        <div class="flex-grow-1">
                            <div class="fw-semibold small"><?= esc(lang('Profile.sacramentalRecordsTitle')) ?></div>
                            <div class="small text-muted mb-2"><?= esc(lang('Profile.sacramentalRecordsHint')) ?></div>
                            <?php if ($canViewParishLife): ?>
                                <a href="<?= esc($sacramentalRecordsUrl, 'attr') ?>" class="btn btn-outline-primary btn-sm">
                                    <i class="bi bi-house-heart" aria-hidden="true"></i> <?= esc(lang('Profile.viewSacramentalRecords')) ?>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Account Tab -->
        <div class="tab-pane fade" id="account-pane" role="tabpanel">
            <div class="row g-3">
                <div class="col-12">
                    <div class="card h-100">
                        <div class="card-header">
                            <h5 class="mb-0"><?= esc(lang('Profile.accountInformation')) ?></h5>
                        </div>
                        <div class="card-body">
                            <ul class="list-group list-group-flush">
                                <li class="list-group-item px-0">
                                    <div class="text-muted small"><?= esc(lang('Profile.canonicalPersonId')) ?></div>
                                    <div>
                                        <?php $personId = (int) ($profile['person_id'] ?? 0); ?>
                                        <?php if ($personId > 0): ?>
                                            <span class="badge border border-secondary text-secondary fw-normal font-monospace">P<?= $personId ?></span>
                                            <small class="text-muted d-block"><?= esc(lang('Profile.canonicalPersonIdHint')) ?></small>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </div>
                                </li>
                                <li class="list-group-item px-0">
                                    <div class="text-muted small"><?= esc(lang('Profile.username')) ?></div>
                                    <div><?= esc($user->username ?? $user->email) ?></div>
                                </li>
                                <li class="list-group-item px-0">
                                    <div class="text-muted small"><?= esc(lang('Profile.email')) ?></div>
                                    <div><?= esc($user->email) ?></div>
                                </li>
                                <li class="list-group-item px-0">
                                    <div class="text-muted small"><?= esc(lang('Profile.memberSince')) ?></div>
                                    <div><?= esc($formatLocalizedDate((string) ($profile['created_at'] ?? ''), 'MMMM d, y', $locale)) ?></div>
                                </li>
                                <li class="list-group-item px-0">
                                    <div class="text-muted small"><?= esc(lang('Profile.lastUpdated')) ?></div>
                                    <div><?= esc($formatLocalizedDate((string) ($profile['updated_at'] ?? ''), 'MMMM d, y h:mm a', $locale)) ?></div>
                                </li>
                                <li class="list-group-item px-0">
                                    <div class="text-muted small"><?= esc(lang('Profile.rolesAndGroups')) ?></div>
                                    <div class="d-flex flex-wrap gap-1">
                                        <?php $userGroups = $userGroups ?? []; ?>
                                        <?php if (!empty($userGroups)): ?>
                                            <?php foreach ($userGroups as $groupName => $groupTitle): ?>
                                                <span class="badge border border-secondary text-secondary fw-normal" title="<?= esc($groupName) ?>"><?= esc($groupTitle) ?></span>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <span class="text-muted"><?= esc(lang('Profile.noRolesAssigned')) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </li>
                                <li class="list-group-item px-0">
                                    <div class="text-muted small"><?= esc(lang('App.navSecurityDevices')) ?></div>
                                    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                        <span class="badge border border-primary text-primary fw-normal">
                                            <?= esc(lang('Auth.trustedDevicesActiveCount', [(int) $securityStatus['trusted_device_count']])) ?>
                                        </span>
                                        <span class="badge border border-<?= $currentDeviceBadgeColor ?> text-<?= $currentDeviceBadgeColor ?> fw-normal">
                                            <?= esc(lang(!empty($securityStatus['current_device_trusted']) ? 'Auth.thisDeviceTrusted' : 'Auth.thisDeviceNotTrusted')) ?>
                                        </span>
                                    </div>
                                    <p class="small text-muted mb-2"><?= esc(lang('Auth.trustedDevicesIntro')) ?></p>
                                    <a href="<?= esc(base_url('session/devices'), 'attr') ?>" class="btn btn-outline-secondary btn-sm">
                                        <i class="bi bi-shield-lock" aria-hidden="true"></i> <?= esc(lang('Auth.manageTrustedDevices')) ?>
                                    </a>
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
        </div>

    </div>

</div>

<?= $this->endSection() ?>