<?php

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */

$routes->get('auth/csrf-token', '\\App\\Controllers\\Auth\\CsrfTokenController::index');

// Scoped magic-link email sender: uses tenant From identity, system transport.
// Registered BEFORE Shield's routes so this POST shadows Shield's default
// login/magic-link handler (first registered route wins). The GET verify
// route is shadowed the same way so the deactivated-account gate in
// ScopedMagicLinkController::verify() runs instead of Shield's verify().
$routes->post('login/magic-link', '\\App\\Controllers\\Auth\\ScopedMagicLinkController::loginAction');
// Keep Shield's 'verify-magic-link' route name on the shadow — the
// magic-link email view builds its link via url_to('verify-magic-link'),
// and a duplicate-URI registration drops the later (named) Shield route.
$routes->get('login/verify-magic-link', '\\App\\Controllers\\Auth\\ScopedMagicLinkController::verify', ['as' => 'verify-magic-link']);

$routes->post('logout', '\\CodeIgniter\\Shield\\Controllers\\LoginController::logoutAction');

// Load Shield authentication routes except register (overridden below).
service('auth')->routes($routes, ['except' => ['register']]);

// Backward-compatible password recovery aliases.
$routes->addRedirect('forgot-password', 'login/magic-link');
$routes->addRedirect('reset-password', 'login/magic-link');
// Legacy URL redirects for the old "churches" path.
$routes->addRedirect('churches', 'parish_list');
$routes->addRedirect('churches/(:any)', 'parish_list/$1');
// Canonical parish-list URLs.
$routes->addRedirect('parishes', 'parish_list');
$routes->addRedirect('parishes/(:any)', 'parish_list/$1');
$routes->addRedirect('parish', 'parish_list');
$routes->addRedirect('parish/(:any)', 'parish_list/$1');
$routes->addRedirect('chart-of-accounts', 'finance/chart-of-accounts');

// Public media endpoints
$routes->get('health', '\\App\\Controllers\\Health::index');
$routes->get('health/ready', '\\App\\Controllers\\Health::ready', ['filter' => ['session', 'permission:system.admin']]);
// media/event-cover is served by MemberPortal\Controllers\PublicAssets::eventCover,
// which enforces EventVisibilityService audience rules (this route previously
// shadowed it and served covers with authentication only).

// Force-reset set-password page (session required; excluded from ForcePasswordResetFilter).
$routes->get('auth/set-password', '\\App\\Controllers\\Auth\\SetPasswordController::show');
$routes->post('auth/set-password', '\\App\\Controllers\\Auth\\SetPasswordController::save');

// Explicit register routes: keep named GET route and custom POST validation flow.
$routes->get('register', '\\App\\Controllers\\Auth\\RegisterController::registerView', ['as' => 'register']);
$routes->get('register/parishes', '\\App\\Controllers\\Auth\\RegisterController::searchParishes', ['as' => 'register-parishes']);
$routes->post('register', '\\App\\Controllers\\Auth\\RegisterController::registerAction');

// System-level email settings.
$routes->get('system/email', '\\App\\Controllers\\SystemEmailSettingsController::index', ['filter' => 'permission:system.admin']);
$routes->post('system/email', '\\App\\Controllers\\SystemEmailSettingsController::save', ['filter' => 'permission:system.admin']);
$routes->post('system/email/test', '\\App\\Controllers\\SystemEmailSettingsController::test', ['filter' => 'permission:system.admin']);
$routes->get('system/email/google/connect', '\\App\\Controllers\\SystemEmailSettingsController::googleConnect', ['filter' => 'permission:system.admin']);
$routes->post('system/email/google/disconnect', '\\App\\Controllers\\SystemEmailSettingsController::googleDisconnect', ['filter' => 'permission:system.admin']);
$routes->get('system/email/microsoft/connect', '\\App\\Controllers\\SystemEmailSettingsController::microsoftConnect', ['filter' => 'permission:system.admin']);
$routes->post('system/email/microsoft/disconnect', '\\App\\Controllers\\SystemEmailSettingsController::microsoftDisconnect', ['filter' => 'permission:system.admin']);

// Shared Google OAuth callback for every email-settings tier. Session-gated;
// tier + scope authorization is re-verified inside the controller against
// the HMAC-signed state payload.
$routes->get('email/oauth/google/callback', '\\App\\Controllers\\EmailOAuthController::callback', ['filter' => 'session']);
$routes->get('email/oauth/microsoft/callback', '\\App\\Controllers\\EmailOAuthController::microsoftCallback', ['filter' => 'session']);

// System-level follow-up workflow management (global sequences/templates).
$routes->group('system/followup-workflow', ['filter' => 'permission:system.admin'], static function ($routes) {
    $routes->get('sequences', '\\App\\Controllers\\SystemFollowupWorkflow::sequences');
    $routes->get('sequences/create', '\\App\\Controllers\\SystemFollowupWorkflow::edit_sequence/0');
    $routes->get('sequences/edit/(:num)', '\\App\\Controllers\\SystemFollowupWorkflow::edit_sequence/$1');
    $routes->post('sequences/save', '\\App\\Controllers\\SystemFollowupWorkflow::saveSequence/0');
    $routes->post('sequences/save/(:num)', '\\App\\Controllers\\SystemFollowupWorkflow::saveSequence/$1');
    $routes->post('sequences/toggle/(:num)', '\\App\\Controllers\\SystemFollowupWorkflow::toggleSequence/$1');
    $routes->post('sequences/delete/(:num)', '\\App\\Controllers\\SystemFollowupWorkflow::deleteSequence/$1');
    $routes->post('sequences/set-default/(:num)', '\\App\\Controllers\\SystemFollowupWorkflow::setUpstreamDefault/$1');

    $routes->post('actions/save', '\\App\\Controllers\\SystemFollowupWorkflow::saveAction/0');
    $routes->post('actions/save/(:num)', '\\App\\Controllers\\SystemFollowupWorkflow::saveAction/$1');
    $routes->post('actions/delete/(:num)', '\\App\\Controllers\\SystemFollowupWorkflow::deleteAction/$1');

    $routes->get('templates', '\\App\\Controllers\\SystemFollowupWorkflow::templates');
    $routes->post('templates/save', '\\App\\Controllers\\SystemFollowupWorkflow::saveTemplate/0');
    $routes->post('templates/save/(:num)', '\\App\\Controllers\\SystemFollowupWorkflow::saveTemplate/$1');
    $routes->post('templates/delete/(:num)', '\\App\\Controllers\\SystemFollowupWorkflow::deleteTemplate/$1');
});

// Load role-based module routes
if (is_file(ROOTPATH . 'Province/Config/Routes.php')) {
    require ROOTPATH . 'Province/Config/Routes.php';
}
if (is_file(ROOTPATH . 'Diocese/Config/Routes.php')) {
    require ROOTPATH . 'Diocese/Config/Routes.php';
}
if (is_file(ROOTPATH . 'Clergy/Config/Routes.php')) {
    require ROOTPATH . 'Clergy/Config/Routes.php';
}
if (is_file(ROOTPATH . 'Parish/Config/Routes.php')) {
    require ROOTPATH . 'Parish/Config/Routes.php';
}
if (is_file(ROOTPATH . 'Worship/Config/Routes.php')) {
    require ROOTPATH . 'Worship/Config/Routes.php';
}
if (is_file(ROOTPATH . 'Finance/Config/Routes.php')) {
    require ROOTPATH . 'Finance/Config/Routes.php';
}
if (is_file(ROOTPATH . 'Volunteer/Config/Routes.php')) {
    require ROOTPATH . 'Volunteer/Config/Routes.php';
}
if (is_file(ROOTPATH . 'MemberPortal/Config/Routes.php')) {
    require ROOTPATH . 'MemberPortal/Config/Routes.php';
}

$routes->group('', ['filter' => 'session'], function ($routes) {
    // Deliberate operational-parish selection for multi-parish clergy
    // (validated server-side against live office grants + home parish).
    $routes->post('context/set-operational-parish', '\\App\\Controllers\\ParishContext::setOperationalParish');

    $routes->group('parish_list', function ($routes) {
        $routes->get('/', '\\Diocese\\Controllers\\Parishes::index');
        $routes->get('create', '\\Diocese\\Controllers\\Parishes::create');
        $routes->post('store', '\\Diocese\\Controllers\\Parishes::store');
        $routes->get('edit/(:num)', '\\Diocese\\Controllers\\Parishes::edit/$1');
        $routes->post('update/(:num)', '\\Diocese\\Controllers\\Parishes::update/$1');
        $routes->get('delete-impact/(:num)', '\\Diocese\\Controllers\\Parishes::deleteImpact/$1');
        $routes->post('delete/(:num)', '\\Diocese\\Controllers\\Parishes::delete/$1');
        $routes->post('bulk-delete', '\\Diocese\\Controllers\\Parishes::bulkDelete');
        $routes->get('(:num)/staff', '\\Diocese\\Controllers\\ParishStaff::staff/$1');
        $routes->post('(:num)/staff/add', '\\Diocese\\Controllers\\ParishStaff::addStaff/$1');
        $routes->post('(:num)/staff/promote', '\\Diocese\\Controllers\\ParishStaff::promoteMember/$1');
        $routes->post('(:num)/staff/remove-role', '\\Diocese\\Controllers\\ParishStaff::removeStaffRole/$1');
        $routes->post('(:num)/staff/demote', '\\Diocese\\Controllers\\ParishStaff::demoteStaff/$1');
    });

    $routes->group('system', ['filter' => 'permission:system.admin'], function ($routes) {
        $routes->get('dashboard', '\\App\\Controllers\\SystemDashboard::index');

        $routes->get('overview', '\\App\\Controllers\\SystemOverview::index');
        $routes->get('mission-outcomes', '\\App\\Controllers\\SystemMissionOutcomes::index');
        $routes->get('liturgical-source', '\\Diocese\\Controllers\\LiturgicalCalendar::index');
        $routes->post('liturgical-source/store', '\\Diocese\\Controllers\\LiturgicalCalendar::store');
        $routes->get('liturgical-source/edit/(:num)', '\\Diocese\\Controllers\\LiturgicalCalendar::edit/$1');
        $routes->post('liturgical-source/update/(:num)', '\\Diocese\\Controllers\\LiturgicalCalendar::update/$1');
        $routes->post('liturgical-source/delete/(:num)', '\\Diocese\\Controllers\\LiturgicalCalendar::delete/$1');
        $routes->post('provinces/store', '\\App\\Controllers\\SystemProvinces::storeProvince');
        $routes->post('provinces/update/(:num)', '\\App\\Controllers\\SystemProvinces::updateProvince/$1');
        $routes->post('provinces/delete/(:num)', '\\App\\Controllers\\SystemProvinces::deleteProvince/$1');
        $routes->post('dioceses/store', '\\App\\Controllers\\SystemDioceses::storeDiocese');
        $routes->post('dioceses/update/(:num)', '\\App\\Controllers\\SystemDioceses::updateDiocese/$1');
        $routes->post('dioceses/delete/(:num)', '\\App\\Controllers\\SystemDioceses::deleteDiocese/$1');
        // Admin creation endpoints split by role to remove client-tamperable role_group.
        $routes->post('admins/store-system', '\\App\\Controllers\\SystemAdminUsers::storeSystemAdmin');
        $routes->post('admins/store-province', '\\App\\Controllers\\SystemAdminUsers::storeProvinceAdmin');
        $routes->post('admins/store-diocese', '\\App\\Controllers\\SystemAdminUsers::storeDioceseAdmin');
        $routes->post('admins/update/(:num)', '\\App\\Controllers\\SystemAdminUsers::updateAdminUser/$1');
        $routes->post('admins/delete/(:num)', '\\App\\Controllers\\SystemAdminUsers::deleteAdminUser/$1');
        $routes->post('admins/transfer-primary/(:num)', '\\App\\Controllers\\SystemPrimary::transferPrimarySystemAdmin/$1');
        $routes->post('admins/reset-password/(:num)', '\\App\\Controllers\\SystemAdminUsers::resetPassword/$1');
        $routes->post('admins/permissions/(:num)', '\\App\\Controllers\\SystemAdminUsers::updateAdminPermissions/$1');
        $routes->post('admins/resend-invitation/(:num)', '\\App\\Controllers\\SystemAdminUsers::resendAdminInvitation/$1');
        $routes->post('admins/grant-diocese-primary/(:num)', '\\App\\Controllers\\SystemAdminUsers::grantDiocesePrimary/$1');
        $routes->post('admins/grant-province-primary/(:num)', '\\App\\Controllers\\SystemAdminUsers::grantProvincePrimary/$1');
        $routes->post('admins/grant-parish-primary/(:num)', '\\App\\Controllers\\SystemAdminUsers::grantParishPrimary/$1');
        $routes->get('system-admins', '\\App\\Controllers\\SystemAdminUsers::listSystemAdmins');
        $routes->get('province-admins', '\\App\\Controllers\\SystemAdminUsers::listProvinceAdmins');
        $routes->get('diocese-admins', '\\App\\Controllers\\SystemAdminUsers::listDioceseAdmins');
        $routes->get('diocesan-ordinaries', '\\App\\Controllers\\SystemDiocesanOrdinaries::index');
        $routes->get('diocesan-ordinaries/review/(:num)', '\\App\\Controllers\\SystemDiocesanOrdinaries::reviewPage/$1');
        $routes->post('diocesan-ordinaries/review/(:num)/store', '\\App\\Controllers\\SystemDiocesanOrdinaries::storeReview/$1');
        $routes->post('diocesan-ordinaries/review/(:num)/confirm', '\\App\\Controllers\\SystemDiocesanOrdinaries::confirmReview/$1');
        $routes->post('diocesan-ordinaries/review/(:num)/reject', '\\App\\Controllers\\SystemDiocesanOrdinaries::rejectReview/$1');
        $routes->post('diocesan-ordinaries/review/(:num)/cancel', '\\App\\Controllers\\SystemDiocesanOrdinaries::cancelReview/$1');
        $routes->post('diocesan-ordinaries/install/(:num)', '\\App\\Controllers\\SystemDiocesanOrdinaries::install/$1');
        $routes->post('diocesan-ordinaries/end/(:num)', '\\App\\Controllers\\SystemDiocesanOrdinaries::endOffice/$1');
        $routes->post('diocesan-ordinaries/retirement/(:num)', '\\App\\Controllers\\SystemDiocesanOrdinaries::scheduleRetirement/$1');
        $routes->post('diocesan-ordinaries/succession/(:num)', '\\App\\Controllers\\SystemDiocesanOrdinaries::succession/$1');

        $routes->get('settings', '\\App\\Controllers\\SystemSettings::index');
        $routes->post('settings/update', '\\App\\Controllers\\SystemSettings::update');
        $routes->get('audit', '\\App\\Controllers\\SystemAudit::index');
        $routes->get('audit/data', '\\App\\Controllers\\SystemAudit::data');

        $routes->get('event-calendars', '\\App\\Controllers\\SystemEventCalendars::index');
        $routes->get('event-calendars/create', '\\App\\Controllers\\SystemEventCalendars::create');
        $routes->post('event-calendars/store', '\\App\\Controllers\\SystemEventCalendars::store');
        $routes->get('event-calendars/edit/(:num)', '\\App\\Controllers\\SystemEventCalendars::edit/$1');
        $routes->post('event-calendars/update/(:num)', '\\App\\Controllers\\SystemEventCalendars::update/$1');
        $routes->post('event-calendars/delete/(:num)', '\\App\\Controllers\\SystemEventCalendars::delete/$1');

        $routes->group('events', function ($routes) {
            $routes->get('/', '\\App\\Controllers\\SystemEvents::index');
            $routes->get('calendar', '\\App\\Controllers\\SystemEvents::calendar');
            $routes->get('view/(:num)', '\\App\\Controllers\\SystemEvents::view/$1');
            $routes->get('create', '\\App\\Controllers\\SystemEvents::create');
            $routes->post('store', '\\App\\Controllers\\SystemEvents::store');
            $routes->get('edit/(:num)', '\\App\\Controllers\\SystemEvents::edit/$1');
            $routes->post('update/(:num)', '\\App\\Controllers\\SystemEvents::update/$1');
            $routes->post('delete/(:num)', '\\App\\Controllers\\SystemEvents::delete/$1');
        });

        $routes->group('chart-of-accounts', function ($routes) {
            $routes->get('/', '\\App\\Controllers\\SystemChartOfAccounts::index');
            $routes->get('create', '\\App\\Controllers\\SystemChartOfAccounts::create');
            $routes->post('store', '\\App\\Controllers\\SystemChartOfAccounts::store');
            $routes->get('edit/(:num)', '\\App\\Controllers\\SystemChartOfAccounts::edit/$1');
            $routes->post('update/(:num)', '\\App\\Controllers\\SystemChartOfAccounts::update/$1');
            $routes->post('toggle/(:num)', '\\App\\Controllers\\SystemChartOfAccounts::toggle/$1');
        });
    });

    // Shared parish-scoped member search for AJAX pickers (bounded payload).
    $routes->get('member-search', '\App\Controllers\MemberSearch::index', ['filter' => 'permission:member.view']);

    $routes->group('attendance', ['filter' => 'session'], function ($routes) {
        $routes->match(['GET', 'POST'], 'checkin', '\App\Controllers\AttendanceController::checkin');
        $routes->get('manual', '\App\Controllers\AttendanceController::manual');
        $routes->post('bulk', '\App\Controllers\AttendanceController::bulk');
        $routes->post('update/(:num)', '\App\Controllers\AttendanceController::update/$1');
        $routes->post('delete/(:num)', '\App\Controllers\AttendanceController::delete/$1');
        $routes->get('search-members', '\App\Controllers\AttendanceController::searchMembers');
        $routes->get('recent/(:num)', '\App\Controllers\AttendanceController::recent/$1');
    });

    // ServiceAttendanceController attendance form/save (new system)
    $routes->group('attendance', ['filter' => 'permission:attendance.view'], function ($routes) {
        $routes->get('form/(:num)', '\App\Controllers\ServiceAttendanceController::attendanceForm/$1');
        $routes->post('save/(:num)', '\App\Controllers\ServiceAttendanceController::saveAttendance/$1');
    });
});

// Public routes

// Digital connection card – accessible without authentication (token-gated per parish)
$routes->get('connect/(:alphanum)', '\\Clergy\\Controllers\\Import::cardForm/$1');
$routes->post('connect/(:alphanum)', '\\Clergy\\Controllers\\Import::digitalCard/$1');
