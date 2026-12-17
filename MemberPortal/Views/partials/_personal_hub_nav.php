<?php
/**
 * Shared Personal Hub navigation.
 *
 * Optional variables supplied through controller common view data:
 * - bool $show_parish_life_nav
 * - bool $can_access_my_dashboard
 * - bool $is_clergy
 * - string $profile_nav_url
 * - bool $profile_pending
 */

$currentUri = trim((string) uri_string(), '/');
$personalNavUser = auth()->loggedIn() ? auth()->user() : null;
$isElevatedPersonalNavUser = $personalNavUser !== null
    && $personalNavUser->inGroup('systemadmin', 'provinceadmin', 'dioceseadmin');

$canAccessParishLifeNav = isset($can_access_my_dashboard)
    ? (bool) $can_access_my_dashboard
    : ($personalNavUser !== null && ! $isElevatedPersonalNavUser);
$showParishLifeNavItem = isset($show_parish_life_nav)
    ? (bool) $show_parish_life_nav
    : $canAccessParishLifeNav;
$showClergyTransferNavItem = isset($is_clergy)
    ? (bool) $is_clergy
    : ($personalNavUser !== null && $personalNavUser->inGroup('clergy'));
$profileNavUrl = isset($profile_nav_url) && trim((string) $profile_nav_url) !== ''
    ? trim((string) $profile_nav_url)
    : 'profile';
$profileNavLabel = ! empty($profile_pending)
    ? lang('Profile.completeProfileNow')
    : lang('App.navProfileSettings');

$personalNavItems = [];

if ($showParishLifeNavItem) {
    $personalNavItems[] = [
        'href'   => 'me',
        'label'  => lang('App.navMyParishLife'),
        'icon'   => 'bi-house-heart',
        'active' => $currentUri === 'me',
    ];
}

$personalNavItems[] = [
    'href'   => $profileNavUrl,
    'label'  => $profileNavLabel,
    'icon'   => 'bi-person-gear',
    'active' => str_starts_with($currentUri, 'profile'),
];

$personalNavItems[] = [
    'href'   => 'session/devices',
    'label'  => lang('App.navSecurityDevices'),
    'icon'   => 'bi-shield-lock',
    'active' => str_starts_with($currentUri, 'session/devices'),
];

if ($showClergyTransferNavItem) {
    $personalNavItems[] = [
        'href'   => 'me/clergy-transfer',
        'label'  => lang('Clergy.navMyTransfer'),
        'icon'   => 'bi-envelope-paper',
        'active' => str_starts_with($currentUri, 'me/clergy-transfer'),
    ];
}
?>

<nav class="personal-hub-nav mb-4" aria-label="<?= esc(lang('App.personalHubNavigation'), 'attr') ?>">
    <ul class="nav nav-pills flex-nowrap overflow-x-auto gap-2 pb-1">
        <?php foreach ($personalNavItems as $item): ?>
            <li class="nav-item">
                <a class="nav-link text-nowrap <?= $item['active'] ? 'active' : '' ?>"
                   href="<?= esc(base_url($item['href']), 'attr') ?>"
                   <?= $item['active'] ? 'aria-current="page"' : '' ?>>
                    <i class="bi <?= esc($item['icon'], 'attr') ?>" aria-hidden="true"></i>
                    <?= esc($item['label']) ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
</nav>
