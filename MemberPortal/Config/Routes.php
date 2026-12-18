<?php

use CodeIgniter\Router\RouteCollection;

/**
 * Member portal routes
 *
 * @var RouteCollection $routes
 */
$routes->get('/', '\\MemberPortal\\Controllers\\PublicHome::index');
$routes->get('sitemap.xml', '\\MemberPortal\\Controllers\\PublicSitemap::index');
$routes->head('sitemap.xml', '\\MemberPortal\\Controllers\\PublicSitemap::index');
$routes->get('privacy-policy', '\\MemberPortal\\Controllers\\PublicLegal::privacyPolicy');
$routes->get('terms-of-service', '\\MemberPortal\\Controllers\\PublicLegal::termsOfService');
$routes->get('.well-known/security.txt', '\\MemberPortal\\Controllers\\PublicLegal::securityTxt');
$routes->get('security.txt', '\\MemberPortal\\Controllers\\PublicLegal::securityTxt');
$routes->get('locale/set/(:segment)', '\\MemberPortal\\Controllers\\PublicLocale::set/$1');
// Upload catch-all is intentionally a hard 404: uploads under
// writable/uploads are tenant data served only via the scoped media/*
// endpoints below (see PublicAssets::PUBLIC_UPLOAD_PREFIX_CHECKS).
$routes->get('uploads/(:any)', '\\MemberPortal\\Controllers\\PublicAssets::serveUpload/$1');
$routes->get('session/keepalive', '\\MemberPortal\\Controllers\\SessionSecurity::keepalive');

// JSON contract endpoints: controller enforces auth/scope and always returns JSON.
$routes->post('families/addMemberNonPortal', '\\MemberPortal\\Controllers\\Family::addMemberNonPortal');
$routes->post('families/enablePortal/(:num)', '\\MemberPortal\\Controllers\\Family::enablePortal/$1');

$routes->group('', ['filter' => 'session'], function ($routes) {
    $routes->get('media/profile-picture/(:num)', '\\MemberPortal\\Controllers\\PublicAssets::profilePicture/$1');
    $routes->get('media/parish-logo/(:num)', '\\MemberPortal\\Controllers\\PublicAssets::parishLogo/$1');
    $routes->get('media/parish-banner/(:num)', '\\MemberPortal\\Controllers\\PublicAssets::parishBanner/$1');
    $routes->get('media/event-cover/(:num)', '\\MemberPortal\\Controllers\\PublicAssets::eventCover/$1');
    $routes->get('media/event-attachment/(:num)', '\\MemberPortal\\Controllers\\PublicAssets::eventAttachment/$1');

    $routes->get('session/device-verify', '\\MemberPortal\\Controllers\\SessionSecurity::deviceVerifyForm');
    $routes->post('session/device-verify', '\\MemberPortal\\Controllers\\SessionSecurity::deviceVerifySubmit');
    $routes->post('session/device-verify/resend', '\\MemberPortal\\Controllers\\SessionSecurity::deviceVerifyResend');

    // Trusted-device management (Security page)
    $routes->get('session/devices', '\\MemberPortal\\Controllers\\SessionSecurity::devices');
    $routes->post('session/devices/revoke/(:num)', '\\MemberPortal\\Controllers\\SessionSecurity::revokeDevice/$1');
    $routes->post('session/devices/revoke-others', '\\MemberPortal\\Controllers\\SessionSecurity::revokeOtherDevices');
    $routes->post('session/devices/forget', '\\MemberPortal\\Controllers\\SessionSecurity::forgetDevice');

    $routes->get('dashboard', '\\MemberPortal\\Controllers\\Dashboard::index');
    $routes->get('dashboard/followup-stats', '\\MemberPortal\\Controllers\\Dashboard::followupStats');
    $routes->get('dashboard/switch/(:num)', '\\MemberPortal\\Controllers\\Dashboard::switchParish/$1');
    $routes->get('me', '\\MemberPortal\\Controllers\\MyDashboard::index');
    $routes->post('me/pledge', '\\MemberPortal\\Controllers\\MyDashboard::submitPledge');
    $routes->get('me/statement', '\\MemberPortal\\Controllers\\MyDashboard::statement');
    $routes->get('me/receipt/(:num)', '\\MemberPortal\\Controllers\\MyDashboard::receipt/$1');
    $routes->get('me/clergy-transfer', '\\MemberPortal\\Controllers\\ClergyTransfer::index');
    $routes->get('me/clergy-transfer/parishes/(:num)', '\\MemberPortal\\Controllers\\ClergyTransfer::parishesForDiocese/$1');
    $routes->post('me/clergy-transfer/store', '\\MemberPortal\\Controllers\\ClergyTransfer::store');
    $routes->post('me/clergy-transfer/withdraw/(:num)', '\\MemberPortal\\Controllers\\ClergyTransfer::withdraw/$1');
    $routes->get('admin/audit-logs', '\\MemberPortal\\Controllers\\AuditLogs::index');
    $routes->get('admin/audit-logs/export-csv', '\\MemberPortal\\Controllers\\AuditLogExports::exportCsv');
    $routes->get('admin/audit-logs/export-json', '\\MemberPortal\\Controllers\\AuditLogExports::exportJson');
    $routes->get('admin/audit-logs/export-pdf', '\\MemberPortal\\Controllers\\AuditLogExports::exportPdf');
    $routes->get('admin/audit-logs/actor-autocomplete', '\\MemberPortal\\Controllers\\AuditLogs::actorAutocomplete');
    $routes->get('admin/audit-logs/load-more', '\\MemberPortal\\Controllers\\AuditLogs::loadMore');
    $routes->get('admin/audit-logs/diff/(:num)', '\\MemberPortal\\Controllers\\AuditLogs::diff/$1');
    $routes->get('admin/audit-logs/statistics', '\\MemberPortal\\Controllers\\AuditLogs::statistics');
    $routes->get('admin/audit-logs/realtime-updates', '\\MemberPortal\\Controllers\\AuditLogs::realtimeUpdates');

    $routes->group('member', ['filter' => 'session'], function ($routes) {
        $routes->get('dashboard', '\\MemberPortal\\Controllers\\Dashboard::index');
    });

    $routes->group('profile', ['filter' => 'session'], function ($routes) {
        $routes->get('/', '\\MemberPortal\\Controllers\\Profile::index');
        $routes->get('edit', '\\MemberPortal\\Controllers\\Profile::edit', ['filter' => 'permission:profile.edit']);
        $routes->post('update', '\\MemberPortal\\Controllers\\Profile::update', ['filter' => 'permission:profile.edit']);
        $routes->post('delete-picture', '\\MemberPortal\\Controllers\\Profile::deletePicture');
        $routes->get('complete', '\\MemberPortal\\Controllers\\ProfileOnboarding::complete');
        $routes->post('complete', '\\MemberPortal\\Controllers\\ProfileOnboarding::completeSubmit');
        $routes->get('join-parish', '\\MemberPortal\\Controllers\\ProfileOnboarding::joinParish');
        $routes->post('join-parish', '\\MemberPortal\\Controllers\\ProfileOnboarding::joinParishSubmit');
    });

    $routes->group('families', ['filter' => 'permission:family.view'], function ($routes) {
        $routes->get('/', '\\MemberPortal\\Controllers\\Family::index');
        $routes->get('view/(:num)', '\\MemberPortal\\Controllers\\Family::view/$1');
        $routes->get('create', '\\MemberPortal\\Controllers\\Family::create', ['filter' => 'permission:family.manage']);
        $routes->post('store', '\\MemberPortal\\Controllers\\Family::store', ['filter' => 'permission:family.manage']);
        $routes->get('edit/(:num)', '\\MemberPortal\\Controllers\\Family::edit/$1', ['filter' => 'permission:family.manage']);
        $routes->post('update/(:num)', '\\MemberPortal\\Controllers\\Family::update/$1', ['filter' => 'permission:family.manage']);
        $routes->post('delete/(:num)', '\\MemberPortal\\Controllers\\Family::delete/$1', ['filter' => 'permission:family.manage']);
        $routes->post('addMember', '\\MemberPortal\\Controllers\\Family::addMember', ['filter' => 'permission:family.manage']);
        $routes->post('removeMember/(:num)', '\\MemberPortal\\Controllers\\Family::removeMember/$1', ['filter' => 'permission:family.manage']);
        $routes->get('available-members/(:num)', '\\MemberPortal\\Controllers\\Family::availableMembers/$1', ['filter' => 'permission:family.manage']);
        $routes->get('available-members', '\\MemberPortal\\Controllers\\Family::availableMembers', ['filter' => 'permission:family.manage']);
    });

    $routes->group('pledges', ['filter' => 'permission:finance.manage'], function ($routes) {
        $routes->get('/', '\\MemberPortal\\Controllers\\AnnualPledges::index');
        $routes->post('store', '\\MemberPortal\\Controllers\\AnnualPledges::store');
        $routes->post('update/(:num)', '\\MemberPortal\\Controllers\\AnnualPledges::update/$1');
        $routes->post('delete/(:num)', '\\MemberPortal\\Controllers\\AnnualPledges::delete/$1');
    });

    $routes->group('leadership', ['filter' => 'permission:leadership_position.manage'], function ($routes) {
        $routes->get('/', '\\MemberPortal\\Controllers\\LeadershipPositions::index');
        // Scoped ecclesial check is enforced in the controller against the
        // position's actual scope (parish vs deanery/diocese).
        $routes->post('store', '\\MemberPortal\\Controllers\\LeadershipPositions::store');
        $routes->post('update/(:num)', '\\MemberPortal\\Controllers\\LeadershipPositions::update/$1');
        $routes->post('delete/(:num)', '\\MemberPortal\\Controllers\\LeadershipPositions::delete/$1');
    });

    // Retired: the standalone conversions screen folded into the visitor
    // directory — /visitors?lifecycle=converted lists converted rows and
    // /visitors/promote|revert-conversion are the canonical endpoints.
    // Legacy URLs redirect to the directory's converted filter.
    $routes->get('guest-conversions', static fn() => redirect()->to(base_url('visitors?lifecycle=converted')));
    $routes->get('visitor-conversions', static fn() => redirect()->to(base_url('visitors?lifecycle=converted')));

    $routes->group('standing', ['filter' => 'permission:member.edit'], function ($routes) {
        $routes->get('/', '\\MemberPortal\\Controllers\\Standing::index');
        $routes->post('refresh', '\\MemberPortal\\Controllers\\Standing::refresh');
        $routes->get('api/summary', '\\MemberPortal\\Controllers\\Standing::summaryApi');
    });
});
