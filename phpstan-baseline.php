<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
	'message' => '#^Array has 2 duplicate keys with value \'organizer_parish_id\' \\(\'organizer_parish_id\', \'organizer_parish_id\'\\)\\.$#',
	'identifier' => 'array.duplicateKey',
	'count' => 1,
	'path' => __DIR__ . '/Clergy/Controllers/Events.php',
];
$ignoreErrors[] = [
	'message' => '#^Offset \'parish_id\' on non\\-empty\\-array on left side of \\?\\? always exists and is not nullable\\.$#',
	'identifier' => 'nullCoalesce.offset',
	'count' => 1,
	'path' => __DIR__ . '/Clergy/Controllers/Events.php',
];
$ignoreErrors[] = [
	'message' => '#^Offset \'id\' on array\\{id\\: int, parish_id\\: int\\|null, name\\: non\\-empty\\-string, channel\\: \'call\'\\|\'email\'\\|\'gift\'\\|\'mail\'\\|\'text\', subject\\: string, body_text\\: string, body_html\\: string, variables\\: string\\} on left side of \\?\\? always exists and is not nullable\\.$#',
	'identifier' => 'nullCoalesce.offset',
	'count' => 1,
	'path' => __DIR__ . '/Clergy/Controllers/FollowupTemplates.php',
];
$ignoreErrors[] = [
	'message' => '#^Offset \'name\' on array\\{id\\: int, parish_id\\: int\\|null, name\\: non\\-empty\\-string, channel\\: \'call\'\\|\'email\'\\|\'gift\'\\|\'mail\'\\|\'text\', subject\\: string, body_text\\: string, body_html\\: string, variables\\: string\\} on left side of \\?\\? always exists and is not nullable\\.$#',
	'identifier' => 'nullCoalesce.offset',
	'count' => 1,
	'path' => __DIR__ . '/Clergy/Controllers/FollowupTemplates.php',
];
$ignoreErrors[] = [
	'message' => '#^Comparison operation "\\>" between int\\<1, max\\> and 0 is always true\\.$#',
	'identifier' => 'greater.alwaysTrue',
	'count' => 1,
	'path' => __DIR__ . '/Clergy/Controllers/People.php',
];
$ignoreErrors[] = [
	'message' => '#^Right side of \\|\\| is always false\\.$#',
	'identifier' => 'booleanOr.rightAlwaysFalse',
	'count' => 1,
	'path' => __DIR__ . '/Clergy/Controllers/People.php',
];
$ignoreErrors[] = [
	'message' => '#^Strict comparison using \\!\\=\\= between mixed and null will always evaluate to true\\.$#',
	'identifier' => 'notIdentical.alwaysTrue',
	'count' => 1,
	'path' => __DIR__ . '/Clergy/Controllers/People.php',
];
$ignoreErrors[] = [
	'message' => '#^Expression on left side of \\?\\? is not nullable\\.$#',
	'identifier' => 'nullCoalesce.expr',
	'count' => 4,
	'path' => __DIR__ . '/Clergy/Controllers/PeopleFinance.php',
];
$ignoreErrors[] = [
	'message' => '#^Expression on left side of \\?\\? is not nullable\\.$#',
	'identifier' => 'nullCoalesce.expr',
	'count' => 4,
	'path' => __DIR__ . '/Clergy/Controllers/PeopleSacraments.php',
];
$ignoreErrors[] = [
	'message' => '#^Offset \'followed_up\' on array\\{first_name\\: mixed, last_name\\: mixed, email\\: mixed, phone\\: mixed, address\\: mixed, preferred_contact_method\\: mixed, source\\: mixed, interests\\: non\\-empty\\-string\\|false\\|null, \\.\\.\\.\\} on left side of \\?\\? always exists and is not nullable\\.$#',
	'identifier' => 'nullCoalesce.offset',
	'count' => 1,
	'path' => __DIR__ . '/Clergy/Controllers/Visitors.php',
];
$ignoreErrors[] = [
	'message' => '#^Match expression does not handle remaining value\\: string$#',
	'identifier' => 'match.unhandled',
	'count' => 2,
	'path' => __DIR__ . '/Diocese/Controllers/ClergyTransfers.php',
];
$ignoreErrors[] = [
	'message' => '#^Array has 2 duplicate keys with value \'parish_options\' \\(\'parish_options\', \'parish_options\'\\)\\.$#',
	'identifier' => 'array.duplicateKey',
	'count' => 1,
	'path' => __DIR__ . '/Diocese/Controllers/Dashboard.php',
];
$ignoreErrors[] = [
	'message' => '#^Negated boolean expression is always true\\.$#',
	'identifier' => 'booleanNot.alwaysTrue',
	'count' => 2,
	'path' => __DIR__ . '/Diocese/Controllers/ParishStaff.php',
];
$ignoreErrors[] = [
	'message' => '#^Strict comparison using \\!\\=\\= between string and null will always evaluate to true\\.$#',
	'identifier' => 'notIdentical.alwaysTrue',
	'count' => 1,
	'path' => __DIR__ . '/Diocese/Controllers/RegistrationRequests.php',
];
$ignoreErrors[] = [
	'message' => '#^Comparison operation "\\>" between int\\<1, max\\> and 0 is always true\\.$#',
	'identifier' => 'greater.alwaysTrue',
	'count' => 2,
	'path' => __DIR__ . '/Finance/Controllers/ChartOfAccounts.php',
];
$ignoreErrors[] = [
	'message' => '#^Offset \'category\' on array\\{fund_id\\: int, date\\: mixed, amount\\: mixed, category\\: string, category_id\\: int\\|null, chart_account_id\\: int, description\\: mixed, notes\\: mixed, \\.\\.\\.\\}\\|array\\{fund_id\\: int, date\\: mixed, amount\\: mixed, category\\: string, category_id\\: int\\|null, chart_account_id\\: int, description\\: mixed, notes\\: mixed\\} on left side of \\?\\? always exists and is not nullable\\.$#',
	'identifier' => 'nullCoalesce.offset',
	'count' => 1,
	'path' => __DIR__ . '/Finance/Controllers/Expenses.php',
];
$ignoreErrors[] = [
	'message' => '#^Offset \'category\' on array\\{parish_id\\: int\\<1, max\\>, fund_id\\: int, date\\: mixed, amount\\: mixed, category\\: string, category_id\\: int\\|null, chart_account_id\\: int, description\\: mixed, \\.\\.\\.\\} on left side of \\?\\? always exists and is not nullable\\.$#',
	'identifier' => 'nullCoalesce.offset',
	'count' => 1,
	'path' => __DIR__ . '/Finance/Controllers/Expenses.php',
];
$ignoreErrors[] = [
	'message' => '#^Offset \'chart_account_id\' on array\\{fund_id\\: int, date\\: mixed, amount\\: mixed, category\\: string, category_id\\: int\\|null, chart_account_id\\: int, description\\: mixed, notes\\: mixed, \\.\\.\\.\\}\\|array\\{fund_id\\: int, date\\: mixed, amount\\: mixed, category\\: string, category_id\\: int\\|null, chart_account_id\\: int, description\\: mixed, notes\\: mixed\\} on left side of \\?\\? always exists and is not nullable\\.$#',
	'identifier' => 'nullCoalesce.offset',
	'count' => 1,
	'path' => __DIR__ . '/Finance/Controllers/Expenses.php',
];
$ignoreErrors[] = [
	'message' => '#^Offset \'chart_account_id\' on array\\{parish_id\\: int\\<1, max\\>, fund_id\\: int, date\\: mixed, amount\\: mixed, category\\: string, category_id\\: int\\|null, chart_account_id\\: int, description\\: mixed, \\.\\.\\.\\} on left side of \\?\\? always exists and is not nullable\\.$#',
	'identifier' => 'nullCoalesce.offset',
	'count' => 1,
	'path' => __DIR__ . '/Finance/Controllers/Expenses.php',
];
$ignoreErrors[] = [
	'message' => '#^Offset \'fund_id\' on array\\{fund_id\\: int, date\\: mixed, amount\\: mixed, category\\: string, category_id\\: int\\|null, chart_account_id\\: int, description\\: mixed, notes\\: mixed, \\.\\.\\.\\}\\|array\\{fund_id\\: int, date\\: mixed, amount\\: mixed, category\\: string, category_id\\: int\\|null, chart_account_id\\: int, description\\: mixed, notes\\: mixed\\} on left side of \\?\\? always exists and is not nullable\\.$#',
	'identifier' => 'nullCoalesce.offset',
	'count' => 1,
	'path' => __DIR__ . '/Finance/Controllers/Expenses.php',
];
$ignoreErrors[] = [
	'message' => '#^Offset \'fund_id\' on array\\{parish_id\\: int\\<1, max\\>, fund_id\\: int, date\\: mixed, amount\\: mixed, category\\: string, category_id\\: int\\|null, chart_account_id\\: int, description\\: mixed, \\.\\.\\.\\} on left side of \\?\\? always exists and is not nullable\\.$#',
	'identifier' => 'nullCoalesce.offset',
	'count' => 1,
	'path' => __DIR__ . '/Finance/Controllers/Expenses.php',
];
$ignoreErrors[] = [
	'message' => '#^Method MemberPortal\\\\Controllers\\\\Dashboard\\:\\:canAccessMemberDashboard\\(\\) is unused\\.$#',
	'identifier' => 'method.unused',
	'count' => 1,
	'path' => __DIR__ . '/MemberPortal/Controllers/Dashboard.php',
];
$ignoreErrors[] = [
	'message' => '#^Method MemberPortal\\\\Controllers\\\\Dashboard\\:\\:resolveExistingProfileTable\\(\\) is unused\\.$#',
	'identifier' => 'method.unused',
	'count' => 1,
	'path' => __DIR__ . '/MemberPortal/Controllers/Dashboard.php',
];
$ignoreErrors[] = [
	'message' => '#^If condition is always true\\.$#',
	'identifier' => 'if.alwaysTrue',
	'count' => 1,
	'path' => __DIR__ . '/MemberPortal/Controllers/Families.php',
];
$ignoreErrors[] = [
	'message' => '#^Unreachable statement \\- code above always terminates\\.$#',
	'identifier' => 'deadCode.unreachable',
	'count' => 1,
	'path' => __DIR__ . '/MemberPortal/Controllers/Families.php',
];
$ignoreErrors[] = [
	'message' => '#^If condition is always true\\.$#',
	'identifier' => 'if.alwaysTrue',
	'count' => 1,
	'path' => __DIR__ . '/MemberPortal/Controllers/FamiliesPages.php',
];
$ignoreErrors[] = [
	'message' => '#^Unreachable statement \\- code above always terminates\\.$#',
	'identifier' => 'deadCode.unreachable',
	'count' => 1,
	'path' => __DIR__ . '/MemberPortal/Controllers/FamiliesPages.php',
];
$ignoreErrors[] = [
	'message' => '#^Expression on left side of \\?\\? is not nullable\\.$#',
	'identifier' => 'nullCoalesce.expr',
	'count' => 2,
	'path' => __DIR__ . '/MemberPortal/Controllers/ProfileOnboarding.php',
];
$ignoreErrors[] = [
	'message' => '#^Empty array passed to foreach\\.$#',
	'identifier' => 'foreach.emptyArray',
	'count' => 1,
	'path' => __DIR__ . '/MemberPortal/Controllers/PublicAssets.php',
];
$ignoreErrors[] = [
	'message' => '#^Property CodeIgniter\\\\Controller\\:\\:\\$response \\(CodeIgniter\\\\HTTP\\\\ResponseInterface\\) on left side of \\?\\? is not nullable\\.$#',
	'identifier' => 'nullCoalesce.property',
	'count' => 1,
	'path' => __DIR__ . '/MemberPortal/Controllers/PublicLegal.php',
];
$ignoreErrors[] = [
	'message' => '#^Constant YEAR not found\\.$#',
	'identifier' => 'constant.notFound',
	'count' => 2,
	'path' => __DIR__ . '/MemberPortal/Controllers/PublicLocale.php',
];
$ignoreErrors[] = [
	'message' => '#^Array has 2 duplicate keys with value \'parish_id\' \\(\'parish_id\', \'parish_id\'\\)\\.$#',
	'identifier' => 'array.duplicateKey',
	'count' => 1,
	'path' => __DIR__ . '/Province/Controllers/EventCalendars.php',
];
$ignoreErrors[] = [
	'message' => '#^Array has 2 duplicate keys with value \'organizer_parish_id\' \\(\'organizer_parish_id\', \'organizer_parish_id\'\\)\\.$#',
	'identifier' => 'array.duplicateKey',
	'count' => 1,
	'path' => __DIR__ . '/Province/Controllers/ProvinceEventsManage.php',
];
$ignoreErrors[] = [
	'message' => '#^Offset \'title\' on array\\{parish_id\\: int, title\\: string, artist\\: non\\-falsy\\-string\\|null, key_signature\\: non\\-falsy\\-string\\|null, tempo\\: non\\-falsy\\-string\\|null, ccli\\: non\\-falsy\\-string\\|null, notes\\: non\\-falsy\\-string\\|null, lyrics\\: non\\-falsy\\-string\\|null, \\.\\.\\.\\} on left side of \\?\\? always exists and is not nullable\\.$#',
	'identifier' => 'nullCoalesce.offset',
	'count' => 1,
	'path' => __DIR__ . '/Worship/Controllers/WorshipPlanning.php',
];
$ignoreErrors[] = [
	'message' => '#^Offset \'title\' on array\\{title\\: string, artist\\: non\\-falsy\\-string\\|null, key_signature\\: non\\-falsy\\-string\\|null, tempo\\: non\\-falsy\\-string\\|null, ccli\\: non\\-falsy\\-string\\|null, notes\\: non\\-falsy\\-string\\|null, lyrics\\: non\\-falsy\\-string\\|null\\} on left side of \\?\\? always exists and is not nullable\\.$#',
	'identifier' => 'nullCoalesce.offset',
	'count' => 1,
	'path' => __DIR__ . '/Worship/Controllers/WorshipPlanning.php',
];
$ignoreErrors[] = [
	'message' => '#^Method App\\\\Controllers\\\\Auth\\\\RegisterController\\:\\:buildParishLookupItems\\(\\) is unused\\.$#',
	'identifier' => 'method.unused',
	'count' => 1,
	'path' => __DIR__ . '/app/Controllers/Auth/RegisterController.php',
];
$ignoreErrors[] = [
	'message' => '#^Method App\\\\Controllers\\\\Auth\\\\RegisterController\\:\\:getValidationRules\\(\\) should return array\\<string, array\\<string, list\\<string\\>\\|string\\>\\> but returns non\\-empty\\-array\\<string, array\\<string, array\\<\'is_unique\'\\|\'max_length\'\\|\'required\'\\|\'valid_email\'\\|int\\<0, max\\>, string\\>\\|string\\>\\>\\.$#',
	'identifier' => 'return.type',
	'count' => 1,
	'path' => __DIR__ . '/app/Controllers/Auth/RegisterController.php',
];
$ignoreErrors[] = [
	'message' => '#^If condition is always false\\.$#',
	'identifier' => 'if.alwaysFalse',
	'count' => 1,
	'path' => __DIR__ . '/app/Controllers/BaseController.php',
];
$ignoreErrors[] = [
	'message' => '#^Result of && is always false\\.$#',
	'identifier' => 'booleanAnd.alwaysFalse',
	'count' => 1,
	'path' => __DIR__ . '/app/Controllers/BaseController.php',
];
$ignoreErrors[] = [
	'message' => '#^Strict comparison using \\!\\=\\= between null and null will always evaluate to false\\.$#',
	'identifier' => 'notIdentical.alwaysFalse',
	'count' => 1,
	'path' => __DIR__ . '/app/Controllers/BaseController.php',
];
$ignoreErrors[] = [
	'message' => '#^Call to function method_exists\\(\\) with \\$this\\(App\\\\Controllers\\\\Diocese\\\\EmailSettingsController\\) and \'audit\' will always evaluate to true\\.$#',
	'identifier' => 'function.alreadyNarrowedType',
	'count' => 2,
	'path' => __DIR__ . '/app/Controllers/Diocese/EmailSettingsController.php',
];
$ignoreErrors[] = [
	'message' => '#^Call to function method_exists\\(\\) with \\$this\\(App\\\\Controllers\\\\Diocese\\\\EmailSettingsController\\) and \'getCommonViewData\' will always evaluate to true\\.$#',
	'identifier' => 'function.alreadyNarrowedType',
	'count' => 2,
	'path' => __DIR__ . '/app/Controllers/Diocese/EmailSettingsController.php',
];
$ignoreErrors[] = [
	'message' => '#^Call to function method_exists\\(\\) with \\$this\\(App\\\\Controllers\\\\Diocese\\\\EmailSettingsController\\) and \'requirePermission\' will always evaluate to true\\.$#',
	'identifier' => 'function.alreadyNarrowedType',
	'count' => 5,
	'path' => __DIR__ . '/app/Controllers/Diocese/EmailSettingsController.php',
];
$ignoreErrors[] = [
	'message' => '#^Constant App\\\\Controllers\\\\DioceseAdminUsers\\:\\:DIOCESE_ADMIN_PERMISSIONS is unused\\.$#',
	'identifier' => 'classConstant.unused',
	'count' => 1,
	'path' => __DIR__ . '/app/Controllers/DioceseAdminUsers.php',
];
$ignoreErrors[] = [
	'message' => '#^Instanceof between CodeIgniter\\\\Database\\\\BaseConnection and CodeIgniter\\\\Database\\\\BaseConnection will always evaluate to true\\.$#',
	'identifier' => 'instanceof.alwaysTrue',
	'count' => 1,
	'path' => __DIR__ . '/app/Controllers/Health.php',
];
$ignoreErrors[] = [
	'message' => '#^Call to function method_exists\\(\\) with \\$this\\(App\\\\Controllers\\\\Parish\\\\EmailSettingsController\\) and \'audit\' will always evaluate to true\\.$#',
	'identifier' => 'function.alreadyNarrowedType',
	'count' => 2,
	'path' => __DIR__ . '/app/Controllers/Parish/EmailSettingsController.php',
];
$ignoreErrors[] = [
	'message' => '#^Call to function method_exists\\(\\) with \\$this\\(App\\\\Controllers\\\\Parish\\\\EmailSettingsController\\) and \'getCommonViewData\' will always evaluate to true\\.$#',
	'identifier' => 'function.alreadyNarrowedType',
	'count' => 2,
	'path' => __DIR__ . '/app/Controllers/Parish/EmailSettingsController.php',
];
$ignoreErrors[] = [
	'message' => '#^Call to function method_exists\\(\\) with \\$this\\(App\\\\Controllers\\\\Parish\\\\EmailSettingsController\\) and \'requirePermission\' will always evaluate to true\\.$#',
	'identifier' => 'function.alreadyNarrowedType',
	'count' => 5,
	'path' => __DIR__ . '/app/Controllers/Parish/EmailSettingsController.php',
];
$ignoreErrors[] = [
	'message' => '#^Call to function method_exists\\(\\) with \\$this\\(App\\\\Controllers\\\\Province\\\\EmailSettingsController\\) and \'audit\' will always evaluate to true\\.$#',
	'identifier' => 'function.alreadyNarrowedType',
	'count' => 2,
	'path' => __DIR__ . '/app/Controllers/Province/EmailSettingsController.php',
];
$ignoreErrors[] = [
	'message' => '#^Call to function method_exists\\(\\) with \\$this\\(App\\\\Controllers\\\\Province\\\\EmailSettingsController\\) and \'getCommonViewData\' will always evaluate to true\\.$#',
	'identifier' => 'function.alreadyNarrowedType',
	'count' => 2,
	'path' => __DIR__ . '/app/Controllers/Province/EmailSettingsController.php',
];
$ignoreErrors[] = [
	'message' => '#^Call to function method_exists\\(\\) with \\$this\\(App\\\\Controllers\\\\Province\\\\EmailSettingsController\\) and \'requirePermission\' will always evaluate to true\\.$#',
	'identifier' => 'function.alreadyNarrowedType',
	'count' => 5,
	'path' => __DIR__ . '/app/Controllers/Province/EmailSettingsController.php',
];
$ignoreErrors[] = [
	'message' => '#^Property App\\\\Controllers\\\\SystemAudit\\:\\:\\$settings is never read, only written\\.$#',
	'identifier' => 'property.onlyWritten',
	'count' => 1,
	'path' => __DIR__ . '/app/Controllers/SystemAudit.php',
];
$ignoreErrors[] = [
	'message' => '#^Call to function method_exists\\(\\) with \\$this\\(App\\\\Controllers\\\\SystemEmailSettingsController\\) and \'audit\' will always evaluate to true\\.$#',
	'identifier' => 'function.alreadyNarrowedType',
	'count' => 2,
	'path' => __DIR__ . '/app/Controllers/SystemEmailSettingsController.php',
];
$ignoreErrors[] = [
	'message' => '#^Call to function method_exists\\(\\) with \\$this\\(App\\\\Controllers\\\\SystemEmailSettingsController\\) and \'getCommonViewData\' will always evaluate to true\\.$#',
	'identifier' => 'function.alreadyNarrowedType',
	'count' => 2,
	'path' => __DIR__ . '/app/Controllers/SystemEmailSettingsController.php',
];
$ignoreErrors[] = [
	'message' => '#^Call to function method_exists\\(\\) with \\$this\\(App\\\\Controllers\\\\SystemEmailSettingsController\\) and \'requirePermission\' will always evaluate to true\\.$#',
	'identifier' => 'function.alreadyNarrowedType',
	'count' => 5,
	'path' => __DIR__ . '/app/Controllers/SystemEmailSettingsController.php',
];
$ignoreErrors[] = [
	'message' => '#^Array has 2 duplicate keys with value \'parish_id\' \\(\'parish_id\', \'parish_id\'\\)\\.$#',
	'identifier' => 'array.duplicateKey',
	'count' => 1,
	'path' => __DIR__ . '/app/Controllers/SystemEventCalendars.php',
];
$ignoreErrors[] = [
	'message' => '#^Array has 2 duplicate keys with value \'organizer_parish_id\' \\(\'organizer_parish_id\', \'organizer_parish_id\'\\)\\.$#',
	'identifier' => 'array.duplicateKey',
	'count' => 1,
	'path' => __DIR__ . '/app/Controllers/SystemEvents.php',
];
$ignoreErrors[] = [
	'message' => '#^Variable \\$post on left side of \\?\\? always exists and is not nullable\\.$#',
	'identifier' => 'nullCoalesce.variable',
	'count' => 1,
	'path' => __DIR__ . '/app/Controllers/SystemSettings.php',
];
$ignoreErrors[] = [
	'message' => '#^Method App\\\\Filters\\\\DioceseScopeFilter\\:\\:after\\(\\) should return CodeIgniter\\\\HTTP\\\\ResponseInterface\\|null but return statement is missing\\.$#',
	'identifier' => 'return.missing',
	'count' => 1,
	'path' => __DIR__ . '/app/Filters/DioceseScopeFilter.php',
];
$ignoreErrors[] = [
	'message' => '#^Method App\\\\Filters\\\\LocaleFilter\\:\\:after\\(\\) should return CodeIgniter\\\\HTTP\\\\ResponseInterface\\|null but return statement is missing\\.$#',
	'identifier' => 'return.missing',
	'count' => 1,
	'path' => __DIR__ . '/app/Filters/LocaleFilter.php',
];
$ignoreErrors[] = [
	'message' => '#^Method App\\\\Filters\\\\LocaleFilter\\:\\:before\\(\\) should return CodeIgniter\\\\HTTP\\\\RequestInterface\\|CodeIgniter\\\\HTTP\\\\ResponseInterface\\|string\\|null but return statement is missing\\.$#',
	'identifier' => 'return.missing',
	'count' => 1,
	'path' => __DIR__ . '/app/Filters/LocaleFilter.php',
];
$ignoreErrors[] = [
	'message' => '#^Call to an undefined method CodeIgniter\\\\HTTP\\\\RequestInterface\\:\\:isAJAX\\(\\)\\.$#',
	'identifier' => 'method.notFound',
	'count' => 1,
	'path' => __DIR__ . '/app/Filters/MaintenanceMode.php',
];
$ignoreErrors[] = [
	'message' => '#^Method App\\\\Filters\\\\MaintenanceMode\\:\\:before\\(\\) should return CodeIgniter\\\\HTTP\\\\RequestInterface\\|CodeIgniter\\\\HTTP\\\\ResponseInterface\\|string\\|null but empty return statement found\\.$#',
	'identifier' => 'return.empty',
	'count' => 4,
	'path' => __DIR__ . '/app/Filters/MaintenanceMode.php',
];
$ignoreErrors[] = [
	'message' => '#^Deprecated in PHP 8\\.4\\: Parameter \\#4 \\$signature \\(string\\) is implicitly nullable via default value null\\.$#',
	'identifier' => 'parameter.implicitlyNullable',
	'count' => 1,
	'path' => __DIR__ . '/app/Models/ReportSignatoryModel.php',
];
$ignoreErrors[] = [
	'message' => '#^Strict comparison using \\=\\=\\= between true and false will always evaluate to false\\.$#',
	'identifier' => 'identical.alwaysFalse',
	'count' => 1,
	'path' => __DIR__ . '/app/Services/ParishReportApprovalService.php',
];
$ignoreErrors[] = [
	'message' => '#^Call to function in_array\\(\\) with arguments \'clergy\'\\|\'finance\'\\|\'followup_coordinator\'\\|\'member\'\\|\'parishadmin\'\\|\'vestry_secretary\'\\|\'volunteer…\'\\|\'worship_coordinator\'\\|\'worship_volunteer\', array\\{\'member\', \'clergy\', \'parishadmin\', \'finance\', \'vestry_secretary\', \'volunteer…\', \'followup_coordinator\', \'worship_coordinator\', \\.\\.\\.\\} and true will always evaluate to true\\.$#',
	'identifier' => 'function.alreadyNarrowedType',
	'count' => 1,
	'path' => __DIR__ . '/app/Services/RegistrationApprovalService.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
