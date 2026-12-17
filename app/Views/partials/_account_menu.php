<?php
/**
 * Shared top-right account menu.
 *
 * Expected layout variable:
 * - string $loggedInName
 *
 * Optional controller common-view variables:
 * - bool $can_access_my_dashboard
 * - bool $show_parish_life_nav
 * - bool $can_edit_profile
 * - bool $is_clergy
 * - bool $profile_pending
 * - string $profile_nav_url
 * - string $dashboard_landing_path
 * - string $role_label
 */

$accountMenuUser = auth()->user();
$accountProfile = is_array($profile ?? null) ? $profile : [];
$accountUserId = (int) ($accountMenuUser->id ?? 0);
$accountMenuName = isset($loggedInName) && trim((string) $loggedInName) !== ''
    ? trim((string) $loggedInName)
    : trim((string) (($accountProfile['first_name'] ?? '') . ' ' . ($accountProfile['last_name'] ?? '')));
if ($accountMenuName === '') {
    $accountMenuName = $accountMenuUser->username ?? $accountMenuUser->email ?? 'User';
}

$accountProfilePicturePath = trim((string) ($accountProfile['profile_picture'] ?? ''));
$accountProfilePictureUrl = ($accountProfilePicturePath !== '' && $accountUserId > 0)
    ? base_url('media/profile-picture/' . $accountUserId)
    : '';

$accountInitialSource = '';
foreach ([$accountProfile['first_name'] ?? '', $accountProfile['last_name'] ?? '', $accountMenuName] as $candidate) {
    $trimmed = trim((string) $candidate);
    if ($trimmed !== '') {
        $accountInitialSource = $trimmed;
        break;
    }
}
if ($accountInitialSource === '') {
    $accountInitial = 'U';
} elseif (function_exists('mb_substr') && function_exists('mb_strtoupper')) {
    $accountInitial = mb_strtoupper(mb_substr($accountInitialSource, 0, 1, 'UTF-8'), 'UTF-8');
} else {
    $accountInitial = strtoupper(substr($accountInitialSource, 0, 1));
}

$isElevatedAccountMenuUser = $accountMenuUser !== null
    && $accountMenuUser->inGroup('systemadmin', 'provinceadmin', 'dioceseadmin');
$canAccessParishLifeAccountMenu = isset($can_access_my_dashboard)
    ? (bool) $can_access_my_dashboard
    : ($accountMenuUser !== null && ! $isElevatedAccountMenuUser);
$showParishLifeAccountMenu = isset($show_parish_life_nav)
    ? (bool) $show_parish_life_nav
    : $canAccessParishLifeAccountMenu;
$profilePendingAccountMenu = (bool) ($profile_pending ?? false);
$canEditProfileAccountMenu = ! $profilePendingAccountMenu && (isset($can_edit_profile)
    ? (bool) $can_edit_profile
    : ($accountMenuUser !== null && $accountMenuUser->can('profile.edit')));
$isClergyAccountMenu = isset($is_clergy)
    ? (bool) $is_clergy
    : ($accountMenuUser !== null && $accountMenuUser->inGroup('clergy'));
$profileNavUrlAccountMenu = isset($profile_nav_url) && trim((string) $profile_nav_url) !== ''
    ? trim((string) $profile_nav_url)
    : 'profile';
$profileAccountMenuLabel = $profilePendingAccountMenu
    ? lang('Profile.completeProfileNow')
    : lang('App.navProfileSettings');
$dashboardLandingPathAccountMenu = isset($dashboard_landing_path) && trim((string) $dashboard_landing_path) !== ''
    ? trim((string) $dashboard_landing_path, '/')
    : '';
$showWorkspaceDashboardAccountMenu = $dashboardLandingPathAccountMenu !== '' && $dashboardLandingPathAccountMenu !== 'me';
$currentAccountMenuPath = '/' . trim((string) uri_string(), '/');
$personalAccountMenuReturnTo = in_array($currentAccountMenuPath, ['/me', '/profile', '/session/devices', '/me/clergy-transfer'], true)
    ? $currentAccountMenuPath
    : null;
$editProfileAccountMenuUrl = base_url('profile/edit');
if ($personalAccountMenuReturnTo !== null && $personalAccountMenuReturnTo !== '/profile') {
    $editProfileAccountMenuUrl .= '?return_to=' . rawurlencode($personalAccountMenuReturnTo);
}
?>

<div class="dropdown account-dropdown">
    <button class="btn account-toggle-btn"
        type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-haspopup="true"
        aria-label="<?= esc(lang('App.navAccount') . ': ' . $accountMenuName, 'attr') ?>"
        title="<?= esc($accountMenuName, 'attr') ?>">
        <?php if ($accountProfilePictureUrl !== ''): ?>
            <img src="<?= esc($accountProfilePictureUrl, 'attr') ?>"
                alt=""
                class="account-avatar-img"
                data-img-fallback="next">
        <?php endif; ?>
        <span class="account-avatar-fallback<?= $accountProfilePictureUrl !== '' ? ' d-none' : '' ?>"
            aria-hidden="true"><?= esc($accountInitial) ?></span>
    </button>
    <ul class="dropdown-menu dropdown-menu-end account-menu shadow-sm">
        <li class="account-menu-header">
            <div class="account-menu-name"><?= esc($accountMenuName) ?></div>
            <?php if (!empty($role_label)): ?>
                <div class="account-menu-role">
                    <span class="badge border border-secondary text-secondary fw-normal"
                        title="<?= esc(lang('App.roleBadgeTitle'), 'attr') ?>"><?= esc($role_label) ?></span>
                </div>
            <?php endif; ?>
        </li>
        <li><hr class="dropdown-divider"></li>
        <?php if ($showWorkspaceDashboardAccountMenu): ?>
            <li>
                <a class="dropdown-item" href="<?= esc(base_url($dashboardLandingPathAccountMenu), 'attr') ?>">
                    <i class="bi bi-speedometer2" aria-hidden="true"></i>
                    <span><?= esc(lang('App.navDashboard')) ?></span>
                </a>
            </li>
            <li><hr class="dropdown-divider"></li>
        <?php endif; ?>
        <?php if ($showParishLifeAccountMenu): ?>
            <li>
                <a class="dropdown-item" href="<?= esc(base_url('me'), 'attr') ?>">
                    <i class="bi bi-house-heart" aria-hidden="true"></i>
                    <span><?= esc(lang('App.navMyParishLife')) ?></span>
                </a>
            </li>
        <?php endif; ?>
        <li>
            <a class="dropdown-item" href="<?= esc(base_url($profileNavUrlAccountMenu), 'attr') ?>">
                <i class="bi bi-person-gear" aria-hidden="true"></i>
                <span><?= esc($profileAccountMenuLabel) ?></span>
            </a>
        </li>
        <?php if ($canEditProfileAccountMenu): ?>
            <li>
                <a class="dropdown-item" href="<?= esc($editProfileAccountMenuUrl, 'attr') ?>">
                    <i class="bi bi-pencil" aria-hidden="true"></i>
                    <span><?= esc(lang('Profile.editProfile')) ?></span>
                </a>
            </li>
        <?php endif; ?>
        <li>
            <a class="dropdown-item" href="<?= esc(base_url('session/devices'), 'attr') ?>">
                <i class="bi bi-shield-lock" aria-hidden="true"></i>
                <span><?= esc(lang('App.navSecurityDevices')) ?></span>
            </a>
        </li>
        <?php if ($isClergyAccountMenu): ?>
            <li>
                <a class="dropdown-item" href="<?= esc(base_url('me/clergy-transfer'), 'attr') ?>">
                    <i class="bi bi-envelope-paper" aria-hidden="true"></i>
                    <span><?= esc(lang('Clergy.navMyTransfer')) ?></span>
                </a>
            </li>
        <?php endif; ?>
        <li><hr class="dropdown-divider"></li>
        <li>
            <a class="dropdown-item" href="<?= esc(base_url('logout'), 'attr') ?>">
                <i class="bi bi-box-arrow-right" aria-hidden="true"></i>
                <span><?= esc(lang('App.navLogout')) ?></span>
            </a>
        </li>
    </ul>
</div>
