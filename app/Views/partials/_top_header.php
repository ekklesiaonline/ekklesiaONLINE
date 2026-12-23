<?php
/**
 * Shared application header.
 * Optional data: page_title, header_profile, scope_icon, scope_name, role_label,
 * profile_nav_url, dashboard_url, dashboard_landing_path, profile_pending,
 * can_access_my_dashboard, show_parish_life_nav, can_edit_profile, is_clergy,
 * show_followup_tasks_badge, operational_parish_options, operational_parish_id.
 */
$headerTitle = $page_title ?? null;
if (empty($headerTitle)) {
    $uri = trim((string) uri_string(), '/');
    $segment = $uri !== '' ? explode('/', $uri)[0] : 'dashboard';
    $segmentMap = [
        'dashboard' => 'App.navDashboard',
        'people' => 'App.navPeople',
        'members' => 'App.navMembers',
        'families' => 'App.navFamilies',
        'services' => 'App.navServices',
        'attendance' => 'App.navAttendance',
        'visitors' => 'App.navVisitors',
        'followup' => 'App.navFollowUp',
        'donations' => 'App.navDonations',
        'expenses' => 'App.navExpenses',
        'budgets' => 'App.navBudgets',
        'reports' => 'App.navReports',
        'volunteers' => 'App.navVolunteers',
        'profile' => 'App.navProfile',
        'parishes' => 'App.navParishes',
        'events' => 'App.navEvents',
        'pledges' => 'App.navPledges',
        'worship-planning' => 'App.navWorshipPlanning',
        'chart-accounts' => 'App.navChartOfAccounts',
        'chart-of-accounts' => 'App.navChartOfAccounts',
    ];

    if (isset($segmentMap[$segment])) {
        $translated = lang($segmentMap[$segment]);
        $headerTitle = ($translated === $segmentMap[$segment])
            ? ucwords(str_replace('-', ' ', $segment))
            : $translated;
    } else {
        $headerTitle = ucwords(str_replace('-', ' ', $segment));
    }
}

$currentUser = auth()->user();
$headerProfile = is_array($header_profile ?? null) ? $header_profile : [];
if ($headerProfile === [] && $currentUser !== null && !empty($currentUser->id)) {
    $loadedHeaderProfile = model('ProfileModel')->where('user_id', (int) $currentUser->id)->first();
    if (is_array($loadedHeaderProfile)) {
        $headerProfile = $loadedHeaderProfile;
    }
}
if ($headerProfile === [] && is_array($profile ?? null)) {
    $headerProfile = $profile;
}
$scopeIcon = trim((string) ($scope_icon ?? 'bi-geo-alt'));
if ($scopeIcon === '') {
    $scopeIcon = 'bi-geo-alt';
}
$scopeName = trim((string) ($scope_name ?? lang('App.scopeAllParishes')));
if ($scopeName === '') {
    $scopeName = lang('App.scopeAllParishes');
}

$loggedInName = trim((string) (($headerProfile['first_name'] ?? '') . ' ' . ($headerProfile['last_name'] ?? '')));
if ($loggedInName === '') {
    $loggedInName = trim((string) (($currentUser?->username ?? '') !== '' ? $currentUser?->username : ($currentUser?->email ?? '')));
}
if ($loggedInName === '') {
    $loggedInName = 'User';
}

$firstInitial = mb_substr(trim((string) ($headerProfile['first_name'] ?? '')), 0, 1);
$lastInitial = mb_substr(trim((string) ($headerProfile['last_name'] ?? '')), 0, 1);
$userInitials = mb_strtoupper($firstInitial . $lastInitial);
if ($userInitials === '') {
    $userInitials = mb_strtoupper(mb_substr($loggedInName, 0, 1));
}

$profilePicturePath = trim((string) ($headerProfile['profile_picture'] ?? ''));
$profilePictureVersion = strtotime((string) ($headerProfile['updated_at'] ?? '')) ?: null;
$profilePictureUrl = ($profilePicturePath !== '' && $currentUser !== null && !empty($currentUser->id))
    ? base_url('media/profile-picture/' . (int) $currentUser->id) . ($profilePictureVersion !== null ? '?v=' . $profilePictureVersion : '')
    : '';

$activeLocale = strtolower((string) service('request')->getLocale());
if (!in_array($activeLocale, ['en', 'es', 'fr'], true)) {
    $activeLocale = 'en';
}

$localeMap = [
    'en' => ['label' => 'EN', 'name' => 'English', 'flag' => '🇺🇸'],
    'es' => ['label' => 'SP', 'name' => 'Spanish', 'flag' => '🇩🇴'],
    'fr' => ['label' => 'FR', 'name' => 'French', 'flag' => '🇫🇷'],
];

$formatMonthYear = static function ($value) use ($activeLocale): string {
    $value = trim((string) $value);
    if ($value === '') {
        return '';
    }

    $timestamp = strtotime($value);
    if ($timestamp === false) {
        return '';
    }

    if (class_exists(\IntlDateFormatter::class)) {
        $formatter = new \IntlDateFormatter(
            $activeLocale,
            \IntlDateFormatter::MEDIUM,
            \IntlDateFormatter::NONE,
            date_default_timezone_get()
        );
        $formatter->setPattern('MMMM y');
        $formatted = $formatter->format($timestamp);
        if (is_string($formatted) && $formatted !== '') {
            return $formatted;
        }
    }

    return date('M Y', $timestamp);
};
$memberSince = $formatMonthYear($headerProfile['created_at'] ?? ($currentUser?->created_at ?? ''));

$roleLabel = trim((string) ($role_label ?? ''));
$profileNavUrl = ltrim((string) ($profile_nav_url ?? 'profile'), '/');
if ($profileNavUrl === '') {
    $profileNavUrl = 'profile';
}
$dashboardUrl = ltrim((string) ($dashboard_url ?? 'me'), '/');
if ($dashboardUrl === '') {
    $dashboardUrl = 'me';
}
$hasDashboardLandingPath = array_key_exists('dashboard_landing_path', get_defined_vars());
$dashboardLandingPath = $hasDashboardLandingPath
    ? trim((string) ($dashboard_landing_path ?? ''), '/')
    : $dashboardUrl;
$showWorkspaceDashboardLink = $hasDashboardLandingPath
    ? ($dashboardLandingPath !== '' && $dashboardLandingPath !== 'me')
    : ($dashboardUrl !== 'me');
$workspaceDashboardHref = $hasDashboardLandingPath ? $dashboardLandingPath : $dashboardUrl;
$workspaceDashboardLabel = $hasDashboardLandingPath ? lang('App.navWorkspaceDashboard') : lang('App.navDashboard');

$isElevatedHeaderUser = $currentUser !== null
    && $currentUser->inGroup('systemadmin', 'provinceadmin', 'dioceseadmin');
$canAccessParishLife = isset($can_access_my_dashboard)
    ? (bool) $can_access_my_dashboard
    : ($currentUser !== null && ! $isElevatedHeaderUser);
$showParishLifeLink = isset($show_parish_life_nav)
    ? (bool) $show_parish_life_nav
    : $canAccessParishLife;

$profilePending = (bool) ($profile_pending ?? false);
$showFollowupTasksBadge = (bool) ($show_followup_tasks_badge ?? false);
$canEditProfile = ! $profilePending && (isset($can_edit_profile)
    ? (bool) $can_edit_profile
    : ($currentUser !== null && $currentUser->can('profile.edit')));
$isClergyMenuUser = isset($is_clergy)
    ? (bool) $is_clergy
    : ($currentUser !== null && $currentUser->inGroup('clergy'));

$currentHeaderPath = '/' . trim((string) uri_string(), '/');
$personalReturnTo = in_array($currentHeaderPath, ['/me', '/session/devices', '/me/clergy-transfer'], true)
    ? $currentHeaderPath
    : null;
$editProfileUrl = base_url('profile/edit');
if ($personalReturnTo !== null) {
    $editProfileUrl .= '?return_to=' . rawurlencode($personalReturnTo);
}

$profileActionUrl = null;
$profileActionLabel = null;
if ($profilePending) {
    $profileActionUrl = base_url($profileNavUrl);
    $profileActionLabel = lang('Profile.completeProfileNow');
} elseif ($canEditProfile) {
    $profileActionUrl = $editProfileUrl;
    $profileActionLabel = lang('Profile.editProfile');
}

$operationalParishOptions = is_array($operational_parish_options ?? null) ? $operational_parish_options : [];
$operationalParishId = (int) ($operational_parish_id ?? 0);

$queryString = (string) service('request')->getServer('QUERY_STRING');
$returnUrl = current_url() . ($queryString !== '' ? '?' . $queryString : '');
$returnPath = '/' . trim((string) uri_string(), '/');
if ($queryString !== '') {
    $returnPath .= '?' . $queryString;
}
?>
<!-- Top Navbar -->
<div class="top-header-bar app-header-bar d-flex align-items-center py-2 mb-3 border-bottom px-3 sticky-top">
    <div class="app-header-title-wrap me-3">
        <h1 class="h4 top-header-title app-header-title text-truncate">
            <i class="bi bi-speedometer2 me-2" aria-hidden="true"></i><?= esc($headerTitle) ?>
        </h1>
        <div class="app-header-scope" title="<?= esc($scopeName, 'attr') ?>">
            <i class="bi <?= esc($scopeIcon, 'attr') ?> flex-shrink-0" aria-hidden="true"></i>
            <?php if (count($operationalParishOptions) > 1): ?>
                <div class="dropdown app-header-scope-dropdown">
                    <button type="button"
                        class="btn btn-link btn-sm p-0 text-decoration-none dropdown-toggle app-header-scope-toggle"
                        data-bs-toggle="dropdown" aria-expanded="false"
                        title="<?= esc(lang('App.switchOperationalParish'), 'attr') ?>">
                        <span class="text-truncate app-header-scope-label"><?= esc($scopeName) ?></span>
                    </button>
                    <ul class="dropdown-menu shadow-sm">
                        <?php foreach ($operationalParishOptions as $optionParishId => $optionParishName): ?>
                            <li>
                                <form method="post" action="<?= base_url('context/set-operational-parish') ?>" class="m-0">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="parish_id" value="<?= (int) $optionParishId ?>">
                                    <input type="hidden" name="return_to" value="<?= esc($returnPath, 'attr') ?>">
                                    <button type="submit" class="dropdown-item <?= (int) $optionParishId === $operationalParishId ? 'active' : '' ?>">
                                        <?= esc($optionParishName) ?>
                                    </button>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php else: ?>
                <span class="text-truncate app-header-scope-label"><?= esc($scopeName) ?></span>
            <?php endif; ?>
        </div>
    </div>

    <div class="app-header-actions top-header-meta ms-auto">
        <?php if ($showFollowupTasksBadge): ?>
            <!-- Pending follow-up tasks badge – populated by the Clergy layout JS poller -->
            <a id="pendingCallsBadge"
                href="<?= base_url('followup-workflow/tasks') ?>"
                class="btn btn-sm btn-outline-warning d-none"
                title="<?= esc(lang('App.pendingCallsBadgeTitle'), 'attr') ?>"
                aria-label="<?= esc(lang('App.pendingCallsAriaLabelSingle'), 'attr') ?>">
                <i class="bi bi-list-task" aria-hidden="true"></i>
                <span id="pendingCallsCount"></span>
            </a>
        <?php endif; ?>

        <button type="button" class="btn btn-outline-secondary btn-sm app-header-icon-btn"
            id="themeToggleBtn" aria-label="<?= esc(lang('App.themeToggle'), 'attr') ?>">
            <i class="bi bi-moon-stars" id="themeToggleIcon" aria-hidden="true"></i>
            <span id="themeToggleLabel" class="visually-hidden"><?= lang('App.themeDark') ?></span>
        </button>

        <div class="dropdown">
            <button class="btn btn-outline-secondary btn-sm dropdown-toggle app-header-language-btn"
                type="button" data-bs-toggle="dropdown" aria-expanded="false"
                aria-label="<?= esc(lang('App.changeLanguage'), 'attr') ?>">
                <i class="bi bi-translate" aria-hidden="true"></i>
                <span class="language-flag"><?= esc((string) $localeMap[$activeLocale]['flag']) ?></span>
                <span><?= esc((string) $localeMap[$activeLocale]['label']) ?></span>
            </button>
            <ul class="dropdown-menu dropdown-menu-end language-menu">
                <?php foreach ($localeMap as $localeCode => $localeMeta): ?>
                    <li>
                        <a class="dropdown-item <?= $activeLocale === $localeCode ? 'active' : '' ?>"
                            href="<?= base_url('locale/set/' . $localeCode . '?return=' . rawurlencode($returnUrl)) ?>">
                            <span class="language-flag"><?= esc((string) $localeMeta['flag']) ?></span>
                            <span><?= esc((string) $localeMeta['name']) ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>

        <div class="dropdown">
            <button class="btn app-header-user-toggle"
                type="button" data-bs-toggle="dropdown" aria-expanded="false"
                aria-label="<?= esc(lang('App.userMenu') . ': ' . $loggedInName, 'attr') ?>"
                title="<?= esc($loggedInName, 'attr') ?>">
                <?php if ($profilePictureUrl !== ''): ?>
                    <img src="<?= esc($profilePictureUrl, 'attr') ?>" class="app-header-user-avatar rounded-circle" alt="" data-img-fallback="next">
                    <span class="app-header-user-fallback d-none" aria-hidden="true"><?= esc($userInitials) ?></span>
                <?php else: ?>
                    <span class="app-header-user-fallback" aria-hidden="true"><?= esc($userInitials) ?></span>
                <?php endif; ?>
            </button>
            <ul class="dropdown-menu dropdown-menu-end app-header-user-menu">
                <li class="app-header-user-header">
                    <?php if ($profilePictureUrl !== ''): ?>
                        <img src="<?= esc($profilePictureUrl, 'attr') ?>"
                            class="app-header-user-avatar-lg rounded-circle shadow-sm"
                            alt="<?= esc(lang('Profile.profilePicture'), 'attr') ?>">
                    <?php else: ?>
                        <span class="app-header-user-fallback app-header-user-fallback-lg" aria-hidden="true"><?= esc($userInitials) ?></span>
                    <?php endif; ?>
                    <div class="fw-semibold mt-2"><?= esc($loggedInName) ?></div>
                    <?php if ($roleLabel !== ''): ?>
                        <div class="small text-muted text-wrap" title="<?= esc(lang('App.roleBadgeTitle'), 'attr') ?>"><?= esc($roleLabel) ?></div>
                    <?php endif; ?>
                    <div class="small text-muted text-truncate">
                        <i class="bi <?= esc($scopeIcon, 'attr') ?>" aria-hidden="true"></i> <?= esc($scopeName) ?>
                    </div>
                    <?php if ($memberSince !== ''): ?>
                        <div class="small text-muted"><?= esc(lang('Profile.memberSince')) ?> · <?= esc($memberSince) ?></div>
                    <?php endif; ?>
                    <?php if ($profilePending): ?>
                        <span class="badge border border-warning text-warning fw-normal mt-1"><?= lang('App.statusPending') ?></span>
                    <?php endif; ?>
                </li>
                <li class="app-header-user-body">
                    <div class="row g-2 text-center">
                        <?php if ($showWorkspaceDashboardLink): ?>
                            <div class="col-4">
                                <a class="app-header-quick-link" href="<?= esc(base_url($workspaceDashboardHref), 'attr') ?>">
                                    <i class="bi bi-speedometer2" aria-hidden="true"></i>
                                    <span><?= esc($workspaceDashboardLabel) ?></span>
                                </a>
                            </div>
                        <?php endif; ?>
                        <?php if ($showParishLifeLink): ?>
                            <div class="col-4">
                                <a class="app-header-quick-link" href="<?= esc(base_url('me'), 'attr') ?>">
                                    <i class="bi bi-house-heart" aria-hidden="true"></i>
                                    <span><?= esc(lang('App.navMyParishLife')) ?></span>
                                </a>
                            </div>
                        <?php endif; ?>
                        <div class="col-4">
                            <a class="app-header-quick-link" href="<?= esc(base_url($profileNavUrl), 'attr') ?>">
                                <i class="bi bi-person-gear" aria-hidden="true"></i>
                                <span><?= esc($profilePending ? lang('Profile.completeProfileNow') : lang('App.navProfileSettings')) ?></span>
                            </a>
                        </div>
                        <div class="col-4">
                            <a class="app-header-quick-link" href="<?= esc(base_url('session/devices'), 'attr') ?>">
                                <i class="bi bi-shield-lock" aria-hidden="true"></i>
                                <span><?= esc(lang('App.navSecurityDevices')) ?></span>
                            </a>
                        </div>
                        <?php if ($isClergyMenuUser): ?>
                            <div class="col-12">
                                <a class="app-header-quick-link" href="<?= esc(base_url('me/clergy-transfer'), 'attr') ?>">
                                    <i class="bi bi-envelope-paper" aria-hidden="true"></i>
                                    <span><?= esc(lang('Clergy.navMyTransfer')) ?></span>
                                </a>
                            </div>
                        <?php endif; ?>
                    </div>
                </li>
                <li class="app-header-user-footer">
                    <?php if ($profileActionUrl !== null && $profileActionLabel !== null): ?>
                        <a href="<?= esc($profileActionUrl, 'attr') ?>" class="btn btn-outline-secondary btn-sm">
                            <?= esc($profileActionLabel) ?>
                        </a>
                    <?php endif; ?>
                    <form method="post" action="<?= base_url('logout') ?>" class="m-0 ms-auto">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-outline-danger btn-sm">
                            <?= lang('Profile.signOut') ?>
                        </button>
                    </form>
                </li>
            </ul>
        </div>
    </div>
</div>
