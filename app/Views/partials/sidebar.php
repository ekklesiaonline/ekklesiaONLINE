<!-- Sidebar -->
<nav class="col-md-3 col-lg-2 d-md-block sidebar p-3">
    <div class="position-sticky">
        <h4 class="d-flex align-items-center justify-content-center gap-2 mb-4">
            <img src="<?= esc(base_url('assets/images/brand/eo-mark-light.png'), 'attr') ?>" alt="" width="28" height="28" class="rounded flex-shrink-0">
            <span>ekklesiaONLINE</span>
        </h4>

        <?php $isProvinceAdminSidebar = auth()->user()->inGroup('provinceadmin') || auth()->user()->can('province.admin'); ?>
        <?php $isDioceseAdminSidebar = auth()->user()->inGroup('dioceseadmin') || auth()->user()->can('diocese.admin'); ?>
        <?php $isSystemAdminSidebar = auth()->user()->inGroup('systemadmin'); ?>
        <?php
        $canViewDiocesanTransfers = false;
        if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar) {
            if (isset($can_view_diocesan_transfers)) {
                $canViewDiocesanTransfers = (bool) $can_view_diocesan_transfers;
            } else {
                try {
                    $canViewDiocesanTransfers = (new \App\Services\EcclesiasticalAuthorityService())->canViewAnyTransfers((int) auth()->id());
                } catch (\Throwable $e) {
                    $canViewDiocesanTransfers = false;
                }
            }
        }
        ?>
        <?php
        $profileNavUrl = (string) ($profile_nav_url ?? 'profile');
        $profilePending = (bool) ($profile_pending ?? false);
        ?>
        <?php
        $isParishAdminSidebar = auth()->user()->inGroup('parishadmin');
        $isFinanceSidebar = auth()->user()->inGroup('finance');
        $isClergySidebar = auth()->user()->inGroup('clergy');
        $isVolunteerCoordSidebar = auth()->user()->inGroup('volunteer_coordinator');
        $isVestrySecretarySidebar = auth()->user()->inGroup('vestry_secretary');
        $isVestrySidebar = auth()->user()->inGroup('vestry_member', 'warden');
        $isFollowupCoordSidebar = auth()->user()->inGroup('followup_coordinator');
        $isWorshipCoordSidebar = auth()->user()->inGroup('worship_coordinator');
        $isParishTier = !$isSystemAdminSidebar && !$isProvinceAdminSidebar && !$isDioceseAdminSidebar
            && ($isParishAdminSidebar || $isFinanceSidebar || $isClergySidebar || $isVolunteerCoordSidebar || $isVestrySecretarySidebar || $isVestrySidebar || $isFollowupCoordSidebar || $isWorshipCoordSidebar);

        $dashboardHref = 'me';
        $dashboardActive = (uri_string() == 'me');
        if ($isSystemAdminSidebar) {
            $dashboardHref = 'system/dashboard';
            $dashboardActive = (uri_string() == 'system/dashboard');
        } elseif ($isProvinceAdminSidebar) {
            $dashboardHref = 'province/dashboard';
            $dashboardActive = (uri_string() == 'province/dashboard');
        } elseif ($isDioceseAdminSidebar) {
            $dashboardHref = 'diocese/dashboard';
            $dashboardActive = str_starts_with(uri_string(), 'diocese/dashboard');
        } elseif ($isParishAdminSidebar) {
            $dashboardHref = 'parish/dashboard';
            $dashboardActive = (uri_string() == 'parish/dashboard');
        } elseif ($isFinanceSidebar) {
            $dashboardHref = 'parish/finance';
            $dashboardActive = (uri_string() == 'parish/finance');
        } elseif ($isVestrySecretarySidebar) {
            $dashboardHref = 'parish/secretary';
            $dashboardActive = (uri_string() == 'parish/secretary');
        } elseif ($isVestrySidebar) {
            $dashboardHref = 'parish/governance';
            $dashboardActive = (uri_string() == 'parish/governance');
        } elseif ($isClergySidebar) {
            // Match BaseController::resolveDashboardScope(): clergy without a
            // home parish land on the clergy portal dashboard instead.
            $clergyParishId = 0;
            try {
                $aff = db_connect()->table('parish_affiliation')
                    ->select('parish_id')
                    ->where('linked_user_id', (int) auth()->id())
                    ->where('deleted_at IS NULL', null, false)
                    ->orderBy('is_primary', 'DESC')
                    ->orderBy('updated_at', 'DESC')
                    ->get()
                    ->getRowArray();
                $clergyParishId = (int) ($aff['parish_id'] ?? 0);
            } catch (\Throwable $e) {
                $clergyParishId = 0;
            }
            // Same fallback as BaseController::getHomeparishId(): accounts
            // without an affiliation yet use the profile parish.
            if ($clergyParishId <= 0) {
                try {
                    $clergyProfile = model('ProfileModel')->where('user_id', (int) auth()->id())->first();
                    $clergyParishId = (int) ($clergyProfile['parish_id'] ?? 0);
                } catch (\Throwable $e) {
                    $clergyParishId = 0;
                }
            }
            if ($clergyParishId <= 0) {
                try {
                    $appointedParishId = (new \App\Services\ClergyAuthorizationService())->resolveAppointedParishId((int) auth()->id());
                    $clergyParishId = (int) ($appointedParishId ?? 0);
                } catch (\Throwable $e) {
                    $clergyParishId = 0;
                }
            }
            $dashboardHref = $clergyParishId > 0 ? 'parish/worship' : 'clergy/dashboard';
            $dashboardActive = (uri_string() == 'parish/worship' || uri_string() == 'clergy/dashboard');
        } elseif ($isVolunteerCoordSidebar) {
            $dashboardHref = 'parish/volunteers';
            $dashboardActive = (uri_string() == 'parish/volunteers');
        } elseif ($isFollowupCoordSidebar) {
            $dashboardHref = 'parish/followup';
            $dashboardActive = (uri_string() == 'parish/followup');
        } elseif ($isWorshipCoordSidebar) {
            $dashboardHref = 'parish/worship';
            $dashboardActive = (uri_string() == 'parish/worship');
        }
        $canonicalDashboardHref = isset($dashboard_landing_path) && trim((string) $dashboard_landing_path) !== ''
            ? trim((string) $dashboard_landing_path, '/')
            : '';
        if ($canonicalDashboardHref !== '') {
            $dashboardHref = $canonicalDashboardHref;
            $currentSidebarUri = uri_string();
            $dashboardActive = $currentSidebarUri === $dashboardHref
                || ($dashboardHref !== 'me' && str_starts_with($currentSidebarUri, $dashboardHref . '/'));
        }

        $dashboardIsParishLife = $dashboardHref === 'me';
        $dashboardLabel = $dashboardIsParishLife
            ? lang('App.navMyParishLife')
            : ($dashboardHref === 'parish/worship'
                ? lang('Dashboard.parishWorshipDashboard')
                : lang('App.navDashboard'));
        $dashboardIcon = $dashboardIsParishLife ? 'bi-house-heart' : 'bi-speedometer2';
        $canAccessMyDashboardSidebar = isset($can_access_my_dashboard)
            ? (bool) $can_access_my_dashboard
            : (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && !$isDioceseAdminSidebar);
        $showParishLifeSidebar = isset($show_parish_life_nav)
            ? (bool) $show_parish_life_nav
            : $canAccessMyDashboardSidebar;
        ?>
        <ul class="nav flex-column">
            <li class="nav-item">
                <a class="nav-link <?= $dashboardActive ? 'active' : '' ?>" href="<?= base_url($dashboardHref) ?>">
                    <i class="bi <?= esc($dashboardIcon, 'attr') ?>" aria-hidden="true"></i> <?= esc($dashboardLabel) ?>
                </a>
            </li>

            <?php if ($isParishTier && $isParishAdminSidebar && !$isFinanceSidebar && !$isClergySidebar): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (uri_string() == 'parish/finance') ? 'active' : '' ?>" href="<?= base_url('parish/finance') ?>">
                        <i class="bi bi-cash-coin" aria-hidden="true"></i> <?= lang('Dashboard.parishFinanceDashboard') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if ($isParishTier && $isParishAdminSidebar && !$isClergySidebar): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (uri_string() == 'parish/worship') ? 'active' : '' ?>" href="<?= base_url('parish/worship') ?>">
                        <i class="bi bi-bible" aria-hidden="true"></i> <?= lang('Dashboard.parishWorshipDashboard') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if ($isParishTier && $isParishAdminSidebar && !$isVestrySidebar): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (uri_string() == 'parish/governance') ? 'active' : '' ?>" href="<?= base_url('parish/governance') ?>">
                        <i class="bi bi-people-fill" aria-hidden="true"></i> <?= lang('Dashboard.parishGovernanceDashboard') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if ($isParishTier && $isParishAdminSidebar && !$isVolunteerCoordSidebar): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (uri_string() == 'parish/volunteers') ? 'active' : '' ?>" href="<?= base_url('parish/volunteers') ?>">
                        <i class="bi bi-people" aria-hidden="true"></i> <?= lang('Dashboard.parishVolunteerDashboard') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if ($isSystemAdminSidebar): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (uri_string() === 'system/overview') ? 'active' : '' ?>" href="<?= base_url('system/overview') ?>">
                        <i class="bi bi-speedometer" aria-hidden="true"></i> <?= lang('App.navSystemOverview') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= (uri_string() === 'system/settings') ? 'active' : '' ?>" href="<?= base_url('system/settings') ?>">
                        <i class="bi bi-gear" aria-hidden="true"></i> <?= lang('System.sectionSettings') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= str_starts_with(uri_string(), 'system/email') ? 'active' : '' ?>" href="<?= base_url('system/email') ?>">
                        <i class="bi bi-envelope-gear" aria-hidden="true"></i> <?= lang('App.navEmailSettings') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= str_starts_with(uri_string(), 'system/chart-of-accounts') ? 'active' : '' ?>" href="<?= base_url('system/chart-of-accounts') ?>">
                        <i class="bi bi-journal-book" aria-hidden="true"></i> <?= lang('App.navChartOfAccounts') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= str_starts_with(uri_string(), 'system/followup-workflow') ? 'active' : '' ?>" href="<?= base_url('system/followup-workflow/sequences') ?>">
                        <i class="bi bi-diagram-3" aria-hidden="true"></i> <?= lang('App.navFollowupWorkflow') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= (uri_string() === 'system/system-admins') ? 'active' : '' ?>" href="<?= base_url('system/system-admins') ?>">
                        <i class="bi bi-person-lock" aria-hidden="true"></i> <?= lang('App.navSystemAdmins') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= (uri_string() === 'system/province-admins') ? 'active' : '' ?>" href="<?= base_url('system/province-admins') ?>">
                        <i class="bi bi-person-badge" aria-hidden="true"></i> <?= lang('App.navProvinceAdmins') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= (uri_string() === 'system/diocese-admins') ? 'active' : '' ?>" href="<?= base_url('system/diocese-admins') ?>">
                        <i class="bi bi-person-badge-fill" aria-hidden="true"></i> <?= lang('App.navDioceseAdmins') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= (uri_string() === 'system/diocesan-ordinaries') ? 'active' : '' ?>" href="<?= base_url('system/diocesan-ordinaries') ?>">
                        <i class="bi bi-person-badge" aria-hidden="true"></i> <?= lang('System.diocesanOrdinariesNav') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= (uri_string() === 'system/mission-outcomes') ? 'active' : '' ?>" href="<?= base_url('system/mission-outcomes') ?>">
                        <i class="bi bi-graph-up-arrow" aria-hidden="true"></i> <?= lang('App.navMissionOutcomes') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= (uri_string() === 'system/liturgical-source') ? 'active' : '' ?>" href="<?= base_url('system/liturgical-source') ?>">
                        <i class="bi bi-journal-bookmark" aria-hidden="true"></i> <?= lang('App.navLiturgicalSource') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= (uri_string() === 'system/event-calendars') ? 'active' : '' ?>" href="<?= base_url('system/event-calendars') ?>">
                        <i class="bi bi-palette" aria-hidden="true"></i> <?= lang('App.navCalendars') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= str_starts_with(uri_string(), 'system/events') ? 'active' : '' ?>" href="<?= base_url('system/events') ?>">
                        <i class="bi bi-calendar2-event" aria-hidden="true"></i> <?= lang('App.navSystemEvents') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= uri_string() === 'system/events/calendar' ? 'active' : '' ?>" href="<?= base_url('system/events/calendar') ?>">
                        <i class="bi bi-calendar3" aria-hidden="true"></i> <?= lang('App.navSystemCalendar') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= (uri_string() === 'parish_list') ? 'active' : '' ?>" href="<?= base_url('parish_list') ?>">
                        <i class="bi bi-building" aria-hidden="true"></i> <?= lang('App.navParishList') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if ($isProvinceAdminSidebar && !$isSystemAdminSidebar): ?>
                <li class="nav-item"><a class="nav-link <?= str_starts_with(uri_string(), 'province/events/calendar') ? 'active' : '' ?>" href="<?= base_url('province/events/calendar') ?>"><i class="bi bi-calendar3" aria-hidden="true"></i> <?= lang('App.navProvinceCalendar') ?></a></li>
                <li class="nav-item"><a class="nav-link <?= uri_string() === 'province/events' ? 'active' : '' ?>" href="<?= base_url('province/events') ?>"><i class="bi bi-calendar2-event" aria-hidden="true"></i> <?= lang('App.navProvinceEvents') ?></a></li>
                <li class="nav-item"><a class="nav-link <?= str_starts_with(uri_string(), 'province/health') ? 'active' : '' ?>" href="<?= base_url('province/health') ?>"><i class="bi bi-heart-pulse" aria-hidden="true"></i> <?= lang('App.navProvinceHealth') ?></a></li>
                <li class="nav-item"><a class="nav-link <?= str_starts_with(uri_string(), 'province/directory') ? 'active' : '' ?>" href="<?= base_url('province/directory') ?>"><i class="bi bi-diagram-3" aria-hidden="true"></i> <?= lang('App.navProvinceDirectory') ?></a></li>
                <?php if (auth()->user()->can('province.diocese_admin.manage')): ?>
                    <li class="nav-item"><a class="nav-link <?= (uri_string() === 'province/diocese-admins') ? 'active' : '' ?>" href="<?= base_url('province/diocese-admins') ?>"><i class="bi bi-person-badge-fill" aria-hidden="true"></i> <?= lang('App.navDioceseAdmins') ?></a></li>
                <?php endif; ?>
                <?php if (auth()->user()->can('report.export')): ?>
                    <li class="nav-item"><a class="nav-link <?= (uri_string() === 'province/report-export') ? 'active' : '' ?>" href="<?= base_url('province/report-export') ?>"><i class="bi bi-download" aria-hidden="true"></i> <?= lang('App.navProvinceReports') ?></a></li>
                <?php endif; ?>
                <li class="nav-item">
                    <a class="nav-link <?= str_starts_with(uri_string(), 'province/email-settings') ? 'active' : '' ?>" href="<?= base_url('province/email-settings') ?>">
                        <i class="bi bi-envelope-gear" aria-hidden="true"></i> <?= lang('App.navEmailSettings') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && auth()->user()->can('parishes.edit')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'parish_list')) ? 'active' : '' ?>" href="<?= base_url('parish_list') ?>">
                        <i class="bi bi-building" aria-hidden="true"></i> <?= lang('App.navParishList') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if ($isDioceseAdminSidebar && !$isSystemAdminSidebar): ?>
                <?php if (auth()->user()->inGroup('dioceseadmin') && auth()->user()->can('deanery.view')): ?>
                    <li class="nav-item">
                        <a class="nav-link <?= str_starts_with(uri_string(), 'diocese/deaneries') ? 'active' : '' ?>" href="<?= base_url('diocese/deaneries/manage') ?>">
                            <i class="bi bi-diagram-3" aria-hidden="true"></i> <?= lang('Leadership.scopeDeanery') ?>
                        </a>
                    </li>
                <?php endif; ?>
                <?php if (auth()->user()->inGroup('dioceseadmin') && auth()->user()->can('leadership_position.manage')): ?>
                    <li class="nav-item">
                        <a class="nav-link <?= str_starts_with(uri_string(), 'leadership') ? 'active' : '' ?>" href="<?= base_url('leadership?scope=diocese') ?>">
                            <i class="bi bi-person-badge" aria-hidden="true"></i> <?= lang('App.navLeadership') ?>
                        </a>
                    </li>
                <?php endif; ?>
                <?php if (auth()->user()->inGroup('dioceseadmin') && auth()->user()->can('clergy.manage')): ?>
                    <li class="nav-item">
                        <a class="nav-link <?= (str_starts_with(uri_string(), 'diocese/clergy') && !str_starts_with(uri_string(), 'diocese/clergy-review/transfers') && !str_starts_with(uri_string(), 'diocese/clergy-transfers')) ? 'active' : '' ?>" href="<?= base_url('diocese/clergy') ?>">
                            <i class="bi bi-person-vcard" aria-hidden="true"></i> <?= lang('Clergy.navClergy') ?>
                        </a>
                    </li>
                <?php endif; ?>
                <?php if ($canViewDiocesanTransfers): ?>
                    <li class="nav-item">
                        <a class="nav-link <?= (str_starts_with(uri_string(), 'diocese/clergy-review/transfers') || str_starts_with(uri_string(), 'diocese/clergy-transfers')) ? 'active' : '' ?>" href="<?= esc(base_url('diocese/clergy-transfers'), 'attr') ?>">
                            <i class="bi bi-envelope-paper" aria-hidden="true"></i> <?= esc(lang('Clergy.navClergyTransfers')) ?>
                        </a>
                    </li>
                <?php endif; ?>
                <li class="nav-item">
                    <a class="nav-link <?= str_starts_with(uri_string(), 'diocese/standing-committee') ? 'active' : '' ?>" href="<?= base_url('diocese/standing-committee') ?>">
                        <i class="bi bi-people" aria-hidden="true"></i> <?= lang('Clergy.navStandingCommittee') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'chart-accounts')) ? 'active' : '' ?>" href="<?= base_url('chart-accounts') ?>">
                        <i class="bi bi-diagram-3" aria-hidden="true"></i> <?= lang('App.navChartOfAccounts') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'diocese/finance')) ? 'active' : '' ?>" href="<?= base_url('diocese/finance') ?>">
                        <i class="bi bi-cash-coin" aria-hidden="true"></i> <?= lang('App.navFinance') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= str_starts_with(uri_string(), 'diocese/email-settings') ? 'active' : '' ?>" href="<?= base_url('diocese/email-settings') ?>">
                        <i class="bi bi-envelope-gear" aria-hidden="true"></i> <?= lang('App.navEmailSettings') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= str_starts_with(uri_string(), 'diocese/followup-workflow') ? 'active' : '' ?>" href="<?= base_url('diocese/followup-workflow/sequences') ?>">
                        <i class="bi bi-diagram-3" aria-hidden="true"></i> <?= lang('App.navFollowupWorkflow') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isDioceseAdminSidebar && $canViewDiocesanTransfers): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'diocese/clergy-review/transfers') || str_starts_with(uri_string(), 'diocese/clergy-transfers')) ? 'active' : '' ?>" href="<?= esc(base_url('diocese/clergy-transfers'), 'attr') ?>">
                        <i class="bi bi-envelope-paper" aria-hidden="true"></i> <?= esc(lang('Clergy.navClergyTransfers')) ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if ($isDioceseAdminSidebar && !$isSystemAdminSidebar && auth()->user()->can('diocese.primary')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'diocese/admins')) ? 'active' : '' ?>" href="<?= base_url('diocese/admins') ?>">
                        <i class="bi bi-person-badge-fill" aria-hidden="true"></i> <?= lang('App.navDioceseAdmins') ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'diocese/parish-admins')) ? 'active' : '' ?>" href="<?= base_url('diocese/parish-admins') ?>">
                        <i class="bi bi-people-fill" aria-hidden="true"></i> <?= lang('App.navParishAdmins') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && !$isDioceseAdminSidebar && auth()->user()->can('member.view')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'people')) ? 'active' : '' ?> d-flex align-items-center justify-content-between" href="<?= base_url('people') ?>">
                        <span><i class="bi bi-people-fill" aria-hidden="true"></i> <?= lang('App.navPeople') ?></span>
                        <?php if (!empty($pending_registrations_sidebar_count) && (int) $pending_registrations_sidebar_count > 0): ?>
                            <span class="badge border border-warning text-warning fw-normal"><?= (int) $pending_registrations_sidebar_count ?></span>
                        <?php endif; ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'members') && !str_starts_with(uri_string(), 'members/dedup')) ? 'active' : '' ?>" href="<?= base_url('members') ?>">
                        <i class="bi bi-people" aria-hidden="true"></i> <?= lang('App.navMembers') ?>
                    </a>
                </li>
                <?php if (auth()->user()->can('member.delete')): ?>
                    <li class="nav-item">
                        <a class="nav-link <?= str_starts_with(uri_string(), 'members/dedup') ? 'active' : '' ?>" href="<?= base_url('members/dedup') ?>">
                            <i class="bi bi-person-exclamation" aria-hidden="true"></i> <?= lang('Members.navDedup') ?>
                        </a>
                    </li>
                <?php endif; ?>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && !$isDioceseAdminSidebar && auth()->user()->can('family.view')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'families')) ? 'active' : '' ?>" href="<?= base_url('families') ?>">
                        <i class="bi bi-house-heart" aria-hidden="true"></i> <?= lang('App.navFamilies') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && !$isDioceseAdminSidebar && auth()->user()->can('groups.view')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'groups')) ? 'active' : '' ?>" href="<?= base_url('groups') ?>">
                        <i class="bi bi-people-fill" aria-hidden="true"></i> <?= lang('App.navGroups') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && !$isDioceseAdminSidebar && auth()->user()->can('messaging.view')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'messages')) ? 'active' : '' ?>" href="<?= base_url('messages') ?>">
                        <i class="bi bi-chat-square-text" aria-hidden="true"></i> <?= lang('App.navMessages') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && !$isDioceseAdminSidebar && auth()->user()->can('service.view')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'services')) ? 'active' : '' ?>" href="<?= base_url('services') ?>">
                        <i class="bi bi-calendar-event" aria-hidden="true"></i> <?= lang('App.navServices') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && ($isDioceseAdminSidebar || $isProvinceAdminSidebar)): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'liturgical-source')) ? 'active' : '' ?>" href="<?= base_url('liturgical-source') ?>">
                        <i class="bi bi-journal-bookmark" aria-hidden="true"></i> <?= lang('App.navLiturgicalSource') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && auth()->user()->can('attendance.view')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'attendance')) ? 'active' : '' ?>" href="<?= base_url('attendance/reports') ?>">
                        <i class="bi bi-clipboard-check" aria-hidden="true"></i> <?= lang('App.navAttendance') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && !$isDioceseAdminSidebar && auth()->user()->can('visitor.view')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'visitors')) ? 'active' : '' ?>" href="<?= base_url('visitors/dashboard') ?>">
                        <i class="bi bi-house-heart" aria-hidden="true"></i> <?= lang('App.navVisitorHub') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && !$isDioceseAdminSidebar && auth()->user()->can('leadership_position.manage')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'leadership')) ? 'active' : '' ?>" href="<?= base_url('leadership') ?>">
                        <i class="bi bi-person-badge" aria-hidden="true"></i> <?= lang('App.navLeadership') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && !$isDioceseAdminSidebar && auth()->user()->can('member.edit')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'standing')) ? 'active' : '' ?>" href="<?= base_url('standing') ?>">
                        <i class="bi bi-award" aria-hidden="true"></i> <?= lang('App.navGoodStanding') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && !$isDioceseAdminSidebar && ($isParishAdminSidebar || auth()->user()->can('finance.manage'))): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'finance/chart-of-accounts') || str_starts_with(uri_string(), 'chart-of-accounts')) ? 'active' : '' ?>" href="<?= base_url('finance/chart-of-accounts') ?>">
                        <i class="bi bi-diagram-3" aria-hidden="true"></i> <?= lang('App.navChartOfAccounts') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php
            $canDonationsSidebar = auth()->user()->can('donation.view');
            $canExpensesSidebar = auth()->user()->can('expense.view');
            $canBudgetsSidebar = auth()->user()->can('finance.view') || auth()->user()->can('budget.view');
            $canBankingSidebar = auth()->user()->can('finance.view');
            $canFundsSidebar = auth()->user()->can('finance.view') || auth()->user()->can('fund.view');
            $canChartSidebar = auth()->user()->can('finance.view');
            $canPledgesSidebar = auth()->user()->can('finance.manage');
            $canFinanceMenuSidebar = $canDonationsSidebar || $canExpensesSidebar || $canBudgetsSidebar
                || $canBankingSidebar || $canFundsSidebar || $canPledgesSidebar;
            ?>
            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && !$isDioceseAdminSidebar && $canFinanceMenuSidebar): ?>
                <?php $isFinanceSectionActive = (str_starts_with(uri_string(), 'donations') || str_starts_with(uri_string(), 'expenses') || str_starts_with(uri_string(), 'budgets') || str_starts_with(uri_string(), 'pledges') || str_starts_with(uri_string(), 'banking') || str_starts_with(uri_string(), 'funds') || str_starts_with(uri_string(), 'finance/chart-of-accounts')); ?>
                <li class="nav-item">
                    <a class="nav-link <?= $isFinanceSectionActive ? 'active' : '' ?>" href="#" data-bs-toggle="collapse" data-bs-target="#financeMenu">
                        <i class="bi bi-cash-coin" aria-hidden="true"></i> <?= lang('App.navFinance') ?>
                    </a>
                    <ul class="collapse nav flex-column ms-3 <?= $isFinanceSectionActive ? 'show' : '' ?>" id="financeMenu">
                        <?php if ($canDonationsSidebar): ?>
                            <li><a class="nav-link <?= str_starts_with(uri_string(), 'donations') ? 'active' : '' ?>" href="<?= base_url('donations') ?>"><?= lang('App.navDonations') ?></a></li>
                        <?php endif; ?>
                        <?php if ($canExpensesSidebar): ?>
                            <li><a class="nav-link <?= str_starts_with(uri_string(), 'expenses') ? 'active' : '' ?>" href="<?= base_url('expenses') ?>"><?= lang('App.navExpenses') ?></a></li>
                        <?php endif; ?>
                        <?php if ($canBudgetsSidebar): ?>
                            <li><a class="nav-link <?= str_starts_with(uri_string(), 'budgets') ? 'active' : '' ?>" href="<?= base_url('budgets') ?>"><?= lang('App.navBudgets') ?></a></li>
                        <?php endif; ?>
                        <?php if ($canBankingSidebar): ?>
                            <li><a class="nav-link <?= str_starts_with(uri_string(), 'banking') ? 'active' : '' ?>" href="<?= base_url('banking') ?>"><?= lang('App.navBanking') ?></a></li>
                        <?php endif; ?>
                        <?php if ($canFundsSidebar): ?>
                            <li><a class="nav-link <?= str_starts_with(uri_string(), 'funds') ? 'active' : '' ?>" href="<?= base_url('funds') ?>"><?= lang('App.navFunds') ?></a></li>
                        <?php endif; ?>
                        <?php if ($canChartSidebar): ?>
                            <li><a class="nav-link <?= str_starts_with(uri_string(), 'finance/chart-of-accounts') ? 'active' : '' ?>" href="<?= base_url('finance/chart-of-accounts') ?>"><?= lang('App.navChartOfAccounts') ?></a></li>
                        <?php endif; ?>
                        <?php if ($canPledgesSidebar): ?>
                            <li><a class="nav-link <?= (str_starts_with(uri_string(), 'pledges')) ? 'active' : '' ?>" href="<?= base_url('pledges') ?>"><?= lang('App.navPledges') ?></a></li>
                        <?php endif; ?>

                    </ul>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && auth()->user()->can('volunteer.manage')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'volunteers')) ? 'active' : '' ?>" href="<?= base_url('volunteers') ?>">
                        <i class="bi bi-person-badge" aria-hidden="true"></i> <?= lang('App.navVolunteers') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && auth()->user()->can('volunteer.schedule')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'volunteers/schedules') || str_starts_with(uri_string(), 'volunteers/schedule') || str_starts_with(uri_string(), 'volunteers/create-schedule') || str_starts_with(uri_string(), 'volunteers/edit-schedule')) ? 'active' : '' ?>" href="<?= base_url('volunteers/schedules') ?>">
                        <i class="bi bi-calendar-check" aria-hidden="true"></i> <?= lang('App.navVolunteerSchedules') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && auth()->user()->can('event.view')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'events')) ? 'active' : '' ?>" href="<?= base_url('events') ?>">
                        <i class="bi bi-calendar2-event" aria-hidden="true"></i> <?= lang('App.navEvents') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && auth()->user()->can('worship.view')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'worship-planning')) ? 'active' : '' ?>" href="<?= base_url('worship-planning') ?>">
                        <i class="bi bi-music-note-beamed" aria-hidden="true"></i> <?= lang('App.navWorshipPlanning') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && !$isDioceseAdminSidebar && (auth()->user()->can('finance.report.view') || auth()->user()->can('finance.view'))): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'reports')) ? 'active' : '' ?>" href="<?= base_url('reports') ?>">
                        <i class="bi bi-bar-chart" aria-hidden="true"></i> <?= lang('App.navReports') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && !$isDioceseAdminSidebar && auth()->user()->can('report.view')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'parochial-report')) ? 'active' : '' ?>" href="<?= base_url('parochial-report') ?>">
                        <i class="bi bi-file-earmark-text" aria-hidden="true"></i> <?= lang('App.navParochialReport') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (!$isSystemAdminSidebar && !$isProvinceAdminSidebar && !$isDioceseAdminSidebar && auth()->user()->can('parish.edit')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= str_starts_with(uri_string(), 'parish/email-settings') ? 'active' : '' ?>" href="<?= base_url('parish/email-settings') ?>">
                        <i class="bi bi-envelope-gear" aria-hidden="true"></i> <?= lang('App.navEmailSettings') ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if ($isSystemAdminSidebar || $isProvinceAdminSidebar || $isDioceseAdminSidebar || auth()->user()->inGroup('parishadmin')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (str_starts_with(uri_string(), 'admin/audit-logs')) ? 'active' : '' ?>" href="<?= base_url('admin/audit-logs') ?>">
                        <i class="bi bi-journal-text" aria-hidden="true"></i> <?= lang('App.navAuditLogs') ?>
                    </a>
                </li>
            <?php endif; ?>

            <li class="nav-item mt-3 pt-3 border-top">
                <span class="d-block px-3 small text-white-50 text-uppercase"><?= esc(lang('App.navPersonalSection')) ?></span>
            </li>

            <?php if ($showParishLifeSidebar && !$dashboardIsParishLife): ?>
                <li class="nav-item">
                    <a class="nav-link <?= (uri_string() == 'me') ? 'active' : '' ?>" href="<?= base_url('me') ?>">
                        <i class="bi bi-house-heart" aria-hidden="true"></i> <?= esc(lang('App.navMyParishLife')) ?>
                    </a>
                </li>
            <?php endif; ?>

            <?php if (auth()->user()->inGroup('clergy')): ?>
                <li class="nav-item">
                    <a class="nav-link <?= str_starts_with(uri_string(), 'me/clergy-transfer') ? 'active' : '' ?>" href="<?= base_url('me/clergy-transfer') ?>">
                        <i class="bi bi-envelope-paper" aria-hidden="true"></i> <?= esc(lang('Clergy.navMyTransfer')) ?>
                    </a>
                </li>
            <?php endif; ?>

            <li class="nav-item">
                <a class="nav-link <?= str_starts_with(uri_string(), 'profile') ? 'active' : '' ?>" href="<?= base_url($profileNavUrl) ?>">
                    <i class="bi bi-person-gear" aria-hidden="true"></i> <?= esc($profilePending ? lang('Profile.completeProfileNow') : lang('App.navProfileSettings')) ?>
                    <?php if ($profilePending): ?>
                        <span class="badge border border-warning text-warning fw-normal ms-2"><?= lang('App.statusPending') ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= str_starts_with(uri_string(), 'session/devices') ? 'active' : '' ?>" href="<?= base_url('session/devices') ?>">
                    <i class="bi bi-shield-lock" aria-hidden="true"></i> <?= esc(lang('App.navSecurityDevices')) ?>
                </a>
            </li>
            <li class="nav-item">
                <form method="post" action="<?= base_url('logout') ?>" class="m-0">
                    <?= csrf_field() ?>
                    <button type="submit" class="nav-link w-100 text-start border-0 bg-transparent">
                        <i class="bi bi-box-arrow-right" aria-hidden="true"></i> <?= lang('App.navLogout') ?>
                    </button>
                </form>
            </li>
        </ul>
    </div>
</nav>
