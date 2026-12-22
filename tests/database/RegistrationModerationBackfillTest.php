<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Services\ClergyAuthorizationService;
use App\Services\ClergyGrantReconciliationService;
use App\Services\ClergyReviewService;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use Config\Services;
use Diocese\Controllers\RegistrationRequests;

/**
 * @internal
 */
final class RegistrationModerationBackfillTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    private string $previousDefaultGroup = 'default';
    /** @var array<string, list<int>> */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        $databaseConfig = config('Database');
        $this->previousDefaultGroup = (string) ($databaseConfig->defaultGroup ?? 'default');
        $databaseConfig->defaultGroup = 'tests';
        helper('auth');
        Services::reset(true);
        Services::injectMock('cache', new MockCache());
        $this->ensureRegistrationRequestsTable();
        $this->ensureParishRoleAuditLogTable();
        \Tests\Support\Database\SystemSettingsTestHelper::createAuditLogTable($this->db);
    }

    protected function tearDown(): void
    {
        $databaseConfig = config('Database');
        $databaseConfig->defaultGroup = $this->previousDefaultGroup;

        try {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers('user_registration_requests', true, false));
            $this->db->resetDataCache();
        } catch (\Throwable $e) {
        }

        if (! empty($this->created['diocese'])) {
            $deaneryIds = array_column(
                $this->db->table('deanery')->whereIn('diocese_id', $this->created['diocese'])->get()->getResultArray(),
                'id'
            );
            if ($deaneryIds !== []) {
                $this->db->table('deanery_parish_membership')->whereIn('deanery_id', $deaneryIds)->delete();
            }
            $this->db->table('deanery')->whereIn('diocese_id', $this->created['diocese'])->delete();
        }
        if (! empty($this->created['users'])) {
            if ($this->db->tableExists('audit_log')) {
                $this->db->table('audit_log')
                    ->whereIn('action', ['clergy.access_grant.backfill', 'clergy.registration_moderate.backfill'])
                    ->delete();
            }
            if ($this->db->tableExists('parish_role_audit_log')) {
                $this->db->table('parish_role_audit_log')->whereIn('target_user_id', $this->created['users'])->delete();
            }
            $this->db->table('parish_affiliation')->whereIn('linked_user_id', $this->created['users'])->delete();
            $this->db->table('permission_role_sync_managed')->whereIn('user_id', $this->created['users'])->delete();
            $this->db->table('auth_permissions_users')->whereIn('user_id', $this->created['users'])->delete();
            $this->db->table('auth_groups_users')->whereIn('user_id', $this->created['users'])->delete();
        }
        foreach ([
            'clergy_access_grant',
            'clergy_ordination',
            'clergy_canonical_status',
            'leadership_position',
            'user_person',
            'profile',
            'auth_identities',
            'users',
            'person',
            'parish',
            'diocese',
            'province',
        ] as $table) {
            if (! empty($this->created[$table])) {
                $this->db->table($table)->whereIn('id', $this->created[$table])->delete();
            }
        }
        $this->created = [];

        if (session_status() === PHP_SESSION_ACTIVE) {
            session()->destroy();
        }
        $_SESSION = [];
        $_POST = [];
        $_GET = [];
        $_REQUEST = [];
        \CodeIgniter\Config\Factories::reset('models');
        Services::reset(true);
        parent::tearDown();
    }

    public function testBackfillDryRunApplyIdempotencyRevocationSafetyAndReconciliation(): void
    {
        [$dioceseId, $parishId, $cathedralId, $missionId, $reviewerId] = $this->seedHierarchyAndReviewer();

        // 1. Eligible approved rector (no registration.moderate grant yet)
        [$rectorUser, $rectorPos] = $this->createApprovedParishCleric($dioceseId, $parishId, 'rector', 1, 'resident', true, '2026-01-15', '2028-12-31', $reviewerId);
        // 2. Eligible approved vicar (no registration.moderate grant yet)
        [$vicarUser, $vicarPos] = $this->createApprovedParishCleric($dioceseId, $missionId, 'vicar', 1, 'resident', true, '2026-02-01', null, $reviewerId);
        // 3. Eligible cathedral_dean with pastoral_in_charge = 1
        [$deanInChargeUser, $deanInChargePos] = $this->createApprovedParishCleric($dioceseId, $cathedralId, 'cathedral_dean', 1, 'resident', true, '2026-02-10', null, $reviewerId);
        // 4. Ineligible cathedral_dean with pastoral_in_charge = 0
        [$deanNoChargeUser, $deanNoChargePos] = $this->createApprovedParishCleric($dioceseId, $cathedralId, 'cathedral_dean', 0, 'resident', true, '2026-02-10', null, $reviewerId);
        // 5. Ineligible suspended priest_in_charge
        [$suspUser, $suspPos] = $this->createApprovedParishCleric($dioceseId, $parishId, 'priest_in_charge', 1, 'suspended', true, '2026-02-15', null, $reviewerId);
        // 6. Explicitly revoked vicar grant (must NEVER be revived)
        [$revokedVicarUser, $revokedVicarPos] = $this->createApprovedParishCleric($dioceseId, $missionId, 'vicar', 1, 'resident', true, '2026-03-01', null, $reviewerId);
        $this->db->table('clergy_access_grant')->insert([
            'user_id'            => $revokedVicarUser,
            'permission'         => 'registration.moderate',
            'scope_type'         => 'parish',
            'scope_id'           => $missionId,
            'source_position_id' => $revokedVicarPos,
            'grant_type'         => 'office',
            'granted_by_user_id' => $reviewerId,
            'starts_at'          => '2026-03-01 00:00:00',
            'revoked_at'         => date('Y-m-d H:i:s'),
            'created_at'         => date('Y-m-d H:i:s'),
        ]);
        // 7. Regional dean (not in target role_codes)
        $deaneryId = $this->insertRow('deanery', ['diocese_id' => $dioceseId, 'code' => 'D-1', 'name' => 'Deanery 1']);
        [$regUser, $regPerson] = $this->createClergyUser($dioceseId, 'resident', true);
        $this->insertRow('leadership_position', [
            'user_id' => $regUser, 'person_id' => $regPerson, 'scope_type' => 'deanery', 'deanery_id' => $deaneryId,
            'role_code' => 'regional_dean', 'title' => 'Regional Dean', 'role_category' => 'clergy',
            'active' => 1, 'started_at' => '2026-01-01', 'approved_by_user_id' => $reviewerId,
            'approved_at' => date('Y-m-d H:i:s'), 'approval_evidence_reference' => 'ev-reg',
        ]);

        $review = new ClergyReviewService($this->db);

        // Dry-run: must not write grants
        $dryRun = $review->backfillRegistrationModerate(false);
        self::assertSame(6, $dryRun['inspected']);
        self::assertSame(4, $dryRun['eligible']);
        self::assertSame(3, $dryRun['would_provision']);
        self::assertSame(0, $dryRun['provisioned']);
        self::assertSame(1, $dryRun['skipped_revoked']);
        self::assertSame(2, $dryRun['skipped_ineligible']);
        self::assertSame(0, $this->db->table('clergy_access_grant')
            ->where('permission', 'registration.moderate')
            ->where('revoked_at', null)
            ->countAllResults());
        self::assertSame(0, $this->db->table('audit_log')
            ->whereIn('action', ['clergy.access_grant.backfill', 'clergy.registration_moderate.backfill'])
            ->countAllResults());

        // Apply: provisions the 3 eligible offices and skips the revoked one
        $applied = $review->backfillRegistrationModerate(true);
        self::assertSame(3, $applied['provisioned']);
        self::assertSame(1, $applied['skipped_revoked']);

        $rectorGrant = $this->db->table('clergy_access_grant')
            ->where('source_position_id', $rectorPos)
            ->where('permission', 'registration.moderate')
            ->get()
            ->getRowArray();
        self::assertNotNull($rectorGrant);
        self::assertSame('2026-01-15 00:00:00', (string) $rectorGrant['starts_at']);
        self::assertSame('2028-12-31 23:59:59', (string) $rectorGrant['ends_at']);
        self::assertSame($reviewerId, (int) $rectorGrant['granted_by_user_id']);

        // AuditService records 1 per-grant event + 1 batch summary after commit
        self::assertSame(3, $this->db->table('audit_log')
            ->where('action', 'clergy.access_grant.backfill')
            ->countAllResults());
        self::assertSame(1, $this->db->table('audit_log')
            ->where('action', 'clergy.registration_moderate.backfill')
            ->countAllResults());

        $rectorAudit = $this->db->table('audit_log')
            ->where('action', 'clergy.access_grant.backfill')
            ->where('entity_id', (int) $rectorGrant['id'])
            ->get()
            ->getRowArray();
        self::assertNotNull($rectorAudit);
        self::assertSame('clergy_access_grant', (string) $rectorAudit['entity_type']);
        self::assertSame($parishId, (int) $rectorAudit['parish_id']);
        self::assertNull($rectorAudit['user_id']);
        $rectorAuditValues = json_decode((string) $rectorAudit['new_values'], true);
        self::assertIsArray($rectorAuditValues);
        self::assertSame('backfill', $rectorAuditValues['provisioning_source'] ?? null);
        self::assertSame($reviewerId, $rectorAuditValues['office_approved_by_id'] ?? null);
        self::assertSame($rectorPos, $rectorAuditValues['source_position_id'] ?? null);
        self::assertSame($rectorUser, $rectorAuditValues['target_user_id'] ?? null);
        self::assertSame('rector', $rectorAuditValues['role_code'] ?? null);
        self::assertSame('registration.moderate', $rectorAuditValues['permission'] ?? null);

        $summaryAudit = $this->db->table('audit_log')
            ->where('action', 'clergy.registration_moderate.backfill')
            ->get()
            ->getRowArray();
        self::assertNotNull($summaryAudit);
        $summaryValues = json_decode((string) $summaryAudit['new_values'], true);
        self::assertIsArray($summaryValues);
        self::assertSame(3, $summaryValues['provisioned'] ?? null);
        self::assertSame(1, $summaryValues['skipped_revoked'] ?? null);

        foreach ([$rectorUser, $vicarUser, $deanInChargeUser] as $uid) {
            self::assertSame(1, $this->db->table('auth_permissions_users')
                ->where('user_id', $uid)
                ->where('permission', 'registration.moderate')
                ->countAllResults());
            self::assertSame(1, $this->db->table('permission_role_sync_managed')
                ->where('user_id', $uid)
                ->where('permission', 'registration.moderate')
                ->where('source_type', 'office')
                ->countAllResults());
        }

        // Ineligible / revoked actors remain without active grants
        foreach ([$deanNoChargeUser, $suspUser, $revokedVicarUser] as $uid) {
            self::assertSame(0, $this->db->table('clergy_access_grant')
                ->where('user_id', $uid)
                ->where('permission', 'registration.moderate')
                ->where('revoked_at', null)
                ->countAllResults());
        }

        // Re-apply: idempotent, skips existing + revoked, no duplicate provenance or audit rows
        $reapplied = $review->backfillRegistrationModerate(true);
        self::assertSame(0, $reapplied['provisioned']);
        self::assertSame(3, $reapplied['skipped_existing']);
        self::assertSame(1, $reapplied['skipped_revoked']);
        self::assertSame(3, $this->db->table('audit_log')
            ->where('action', 'clergy.access_grant.backfill')
            ->countAllResults());
        self::assertSame(1, $this->db->table('audit_log')
            ->where('action', 'clergy.registration_moderate.backfill')
            ->countAllResults());
        self::assertSame(1, $this->db->table('permission_role_sync_managed')
            ->where('user_id', $rectorUser)
            ->where('permission', 'registration.moderate')
            ->countAllResults());

        // Grant reconciliation parity: none of the newly provisioned grants are stale
        $reconcile = (new ClergyGrantReconciliationService($this->db))->reconcile(false);
        self::assertSame(0, $reconcile['stale_sources']);
    }

    public function testDualPathControllerPermissionsAndRestrictionsAfterBackfill(): void
    {
        [$dioceseId, $parishId, $cathedralId, $missionId, $reviewerId] = $this->seedHierarchyAndReviewer();
        [$rectorUser, $rectorPos] = $this->createApprovedParishCleric($dioceseId, $parishId, 'rector', 1, 'resident', true, '2026-01-01', null, $reviewerId);
        // Existing appointed rector already holds pastoral.parish.view from pre-rollout approval
        $this->insertRow('clergy_access_grant', [
            'user_id'            => $rectorUser,
            'permission'         => 'pastoral.parish.view',
            'scope_type'         => 'parish',
            'scope_id'           => $parishId,
            'source_position_id' => $rectorPos,
            'grant_type'         => 'office',
            'granted_by_user_id' => $reviewerId,
            'starts_at'          => '2026-01-01 00:00:00',
            'created_at'         => date('Y-m-d H:i:s'),
        ]);
        [$deanNoChargeUser] = $this->createApprovedParishCleric($dioceseId, $cathedralId, 'cathedral_dean', 0, 'resident', true, '2026-01-01', null, $reviewerId);

        (new ClergyReviewService($this->db))->backfillRegistrationModerate(true);

        // Dual parishadmin + provinceadmin must be denied
        $dualUser = $this->insertRow('users', ['username' => 'dual.prov.admin', 'active' => 1]);
        $this->insertRow('auth_groups_users', ['user_id' => $dualUser, 'group' => 'parishadmin', 'created_at' => date('Y-m-d H:i:s')]);
        $this->insertRow('auth_groups_users', ['user_id' => $dualUser, 'group' => 'provinceadmin', 'created_at' => date('Y-m-d H:i:s')]);
        $this->insertRow('profile', ['user_id' => $dualUser, 'parish_id' => $parishId, 'portal_access' => 'enabled']);

        $applicantApprove = $this->createApplicantRequest($parishId, $dioceseId, 'member');
        $applicantDismiss = $this->createApplicantRequest($parishId, $dioceseId, 'member');
        $applicantConsult = $this->createApplicantRequest($parishId, $dioceseId, 'member');
        $applicantBan     = $this->createApplicantRequest($parishId, $dioceseId, 'member');
        $applicantFinance = $this->createApplicantRequest($parishId, $dioceseId, 'finance');

        // Backfilled rector (clergy group only, NOT parishadmin)
        $this->injectAuth($rectorUser, ['member.view', 'pastoral.parish.view', 'registration.moderate'], ['clergy']);
        session()->set('operational_parish_id', $parishId);

        $request = service('request');
        $request->setMethod('post');
        $controller = new RegistrationRequests();
        $controller->initController($request, service('response'), service('logger'));

        // Approve member -> visitor affiliation
        $respApprove = $controller->approve($applicantApprove['reqId']);
        self::assertInstanceOf(RedirectResponse::class, $respApprove);
        self::assertNull(session()->getFlashdata('error'), (string) session()->getFlashdata('error'));
        $approvedRow = $this->db->table('user_registration_requests')->where('id', $applicantApprove['reqId'])->get()->getRowArray();
        self::assertSame('approved', (string) ($approvedRow['status'] ?? ''));
        $aff = $this->db->table('parish_affiliation')->where('linked_user_id', $applicantApprove['userId'])->where('parish_id', $parishId)->get()->getRowArray();
        self::assertSame('visitor', (string) ($aff['membership_status'] ?? ''));

        // Clergy path rejects non-member requested_role
        $controller->approve($applicantFinance['reqId']);
        $financeRow = $this->db->table('user_registration_requests')->where('id', $applicantFinance['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($financeRow['status'] ?? ''));

        // Dismiss
        $controller->dismiss($applicantDismiss['reqId']);
        $dismissedRow = $this->db->table('user_registration_requests')->where('id', $applicantDismiss['reqId'])->get()->getRowArray();
        self::assertSame('dismissed', (string) ($dismissedRow['status'] ?? ''));

        // Consult (escalate)
        $request->setGlobal('post', ['escalate_notes' => 'Verify prior parish']);
        $controller->escalate($applicantConsult['reqId']);
        $consultRow = $this->db->table('user_registration_requests')->where('id', $applicantConsult['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($consultRow['status'] ?? ''));
        self::assertSame('Verify prior parish', (string) ($consultRow['review_notes'] ?? ''));

        // Ban without reason rejected, then ban with reason succeeds
        $request->setGlobal('post', ['ban_reason' => '   ']);
        $controller->ban($applicantBan['reqId']);
        $banRow1 = $this->db->table('user_registration_requests')->where('id', $applicantBan['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($banRow1['status'] ?? ''));

        $request->setGlobal('post', ['ban_reason' => 'Confirmed bot spam']);
        $controller->ban($applicantBan['reqId']);
        $banRow2 = $this->db->table('user_registration_requests')->where('id', $applicantBan['reqId'])->get()->getRowArray();
        self::assertSame('banned', (string) ($banRow2['status'] ?? ''));
        self::assertSame('Confirmed bot spam', (string) ($banRow2['review_notes'] ?? ''));

        // Dual parishadmin + provinceadmin is denied
        $this->injectAuth($dualUser, ['member.view', 'registration.moderate'], ['parishadmin', 'provinceadmin']);
        $dualController = new RegistrationRequests();
        $dualController->initController($request, service('response'), service('logger'));
        $dualController->approve($applicantFinance['reqId']);
        $stillPending = $this->db->table('user_registration_requests')->where('id', $applicantFinance['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($stillPending['status'] ?? ''));

        // Cathedral dean with pastoral_in_charge = 0 is denied
        $this->injectAuth($deanNoChargeUser, ['member.view', 'registration.moderate'], ['clergy']);
        session()->set('operational_parish_id', $cathedralId);
        $deanController = new RegistrationRequests();
        $deanController->initController($request, service('response'), service('logger'));
        $cathedralReq = $this->createApplicantRequest($cathedralId, $dioceseId, 'member');
        $deanController->approve($cathedralReq['reqId']);
        $stillPendingCath = $this->db->table('user_registration_requests')->where('id', $cathedralReq['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($stillPendingCath['status'] ?? ''));
    }

    public function testBackfillFailureOnSecondOfficeRollsBackEntireBatchAndCommandReturnsExitError(): void
    {
        [$dioceseId, $parishId, , $missionId, $reviewerId] = $this->seedHierarchyAndReviewer();
        [$rector1User] = $this->createApprovedParishCleric($dioceseId, $parishId, 'rector', 1, 'resident', true, '2026-01-01', null, $reviewerId);
        [$vicar2User]  = $this->createApprovedParishCleric($dioceseId, $missionId, 'vicar', 1, 'resident', true, '2026-02-01', null, $reviewerId);

        $grantTable = $this->db->protectIdentifiers('clergy_access_grant', true, false);
        $this->db->query(
            "CREATE TRIGGER trg_fail_second_backfill_grant
             BEFORE INSERT ON {$grantTable}
             FOR EACH ROW
             WHEN NEW.user_id = {$vicar2User} AND NEW.permission = 'registration.moderate'
             BEGIN
                 SELECT RAISE(ABORT, 'simulated failure on second office');
             END;"
        );

        try {
            $review = new ClergyReviewService($this->db);
            $threw = false;
            try {
                $review->backfillRegistrationModerate(true);
            } catch (\Throwable $e) {
                $threw = true;
            }
            self::assertTrue($threw, 'Batch apply must throw when any office grant fails.');

            // Zero partial grants or Shield permissions for BOTH the first and second office
            foreach ([$rector1User, $vicar2User] as $uid) {
                self::assertSame(0, $this->db->table('clergy_access_grant')
                    ->where('user_id', $uid)
                    ->where('permission', 'registration.moderate')
                    ->countAllResults());
                self::assertSame(0, $this->db->table('auth_permissions_users')
                    ->where('user_id', $uid)
                    ->where('permission', 'registration.moderate')
                    ->countAllResults());
                self::assertSame(0, $this->db->table('permission_role_sync_managed')
                    ->where('user_id', $uid)
                    ->where('permission', 'registration.moderate')
                    ->countAllResults());
            }

            // CLI command returns EXIT_ERROR on failure and EXIT_SUCCESS once trigger is removed
            self::assertSame(0, $this->db->table('audit_log')
                ->whereIn('action', ['clergy.access_grant.backfill', 'clergy.registration_moderate.backfill'])
                ->countAllResults());

            \CodeIgniter\CLI\CLI::init();
            $refl = new \ReflectionProperty(\CodeIgniter\CLI\CLI::class, 'options');
            $prevOptions = $refl->getValue();
            $refl->setValue(null, ['apply' => '']);

            $command = new \App\Commands\ProvisionRegistrationModerate(service('logger'), service('commands'));
            ob_start();
            try {
                $exitFail = $command->run([]);
            } finally {
                ob_end_clean();
            }
            self::assertSame(EXIT_ERROR, $exitFail);
            self::assertSame(0, $this->db->table('audit_log')
                ->whereIn('action', ['clergy.access_grant.backfill', 'clergy.registration_moderate.backfill'])
                ->countAllResults());

            $this->db->query('DROP TRIGGER IF EXISTS trg_fail_second_backfill_grant');

            // Invalid --actor values are rejected before writing grants or audit rows
            $refl->setValue(null, []);
            foreach (['999999', 'abc'] as $badActor) {
                ob_start();
                try {
                    $exitBadActor = $command->run(['apply' => '', 'actor' => $badActor]);
                } finally {
                    ob_end_clean();
                }
                self::assertSame(EXIT_ERROR, $exitBadActor);
            }
            self::assertSame(0, $this->db->table('clergy_access_grant')
                ->whereIn('user_id', [$rector1User, $vicar2User])
                ->where('permission', 'registration.moderate')
                ->countAllResults());
            self::assertSame(0, $this->db->table('audit_log')
                ->whereIn('action', ['clergy.access_grant.backfill', 'clergy.registration_moderate.backfill'])
                ->countAllResults());

            $operatorId = $this->insertRow('users', ['username' => 'ops.actor.' . uniqid(), 'active' => 1]);
            ob_start();
            try {
                $exitOk = $command->run(['apply' => '', 'actor' => (string) $operatorId]);
            } finally {
                ob_end_clean();
                $refl->setValue(null, $prevOptions);
            }
            self::assertSame(EXIT_SUCCESS, $exitOk);
            self::assertSame(2, $this->db->table('clergy_access_grant')
                ->whereIn('user_id', [$rector1User, $vicar2User])
                ->where('permission', 'registration.moderate')
                ->countAllResults());

            $cliGrantAudits = $this->db->table('audit_log')
                ->where('action', 'clergy.access_grant.backfill')
                ->get()
                ->getResultArray();
            self::assertCount(2, $cliGrantAudits);
            foreach ($cliGrantAudits as $auditRow) {
                self::assertSame($operatorId, (int) $auditRow['user_id']);
                $vals = json_decode((string) $auditRow['new_values'], true);
                self::assertSame('cli_backfill', $vals['provisioning_source'] ?? null);
                self::assertSame($reviewerId, $vals['office_approved_by_id'] ?? null);
            }
            $cliSummaryAudit = $this->db->table('audit_log')
                ->where('action', 'clergy.registration_moderate.backfill')
                ->get()
                ->getRowArray();
            self::assertNotNull($cliSummaryAudit);
            self::assertSame($operatorId, (int) $cliSummaryAudit['user_id']);
        } finally {
            $this->db->query('DROP TRIGGER IF EXISTS trg_fail_second_backfill_grant');
        }
    }

    public function testCommandRejectsInvalidApplyValuesAndTreatsFalseApplyAsDryRun(): void
    {
        [$dioceseId, $parishId, , , $reviewerId] = $this->seedHierarchyAndReviewer();
        [$rectorUser] = $this->createApprovedParishCleric($dioceseId, $parishId, 'rector', 1, 'resident', true, '2026-01-01', null, $reviewerId);

        \CodeIgniter\CLI\CLI::init();
        $refl = new \ReflectionProperty(\CodeIgniter\CLI\CLI::class, 'options');
        $prevOptions = $refl->getValue();
        $command = new \App\Commands\ProvisionRegistrationModerate(service('logger'), service('commands'));

        try {
            $refl->setValue(null, []);
            foreach ([
                ['apply=false' => null],
                ['apply' => 'false'],
                ['apply=0' => null],
                ['apply=no' => null],
                ['apply=off' => null],
            ] as $falsyParams) {
                ob_start();
                try {
                    $exit = $command->run($falsyParams);
                } finally {
                    ob_end_clean();
                }
                self::assertSame(EXIT_SUCCESS, $exit);
            }

            // Also verify --apply=false via CLI::getOptions()
            $refl->setValue(null, ['apply=false' => '']);
            ob_start();
            try {
                $exitCliFalse = $command->run([]);
            } finally {
                ob_end_clean();
            }
            self::assertSame(EXIT_SUCCESS, $exitCliFalse);

            self::assertSame(0, $this->db->table('clergy_access_grant')
                ->where('user_id', $rectorUser)
                ->where('permission', 'registration.moderate')
                ->countAllResults());
            self::assertSame(0, $this->db->table('auth_permissions_users')
                ->where('user_id', $rectorUser)
                ->where('permission', 'registration.moderate')
                ->countAllResults());
            self::assertSame(0, $this->db->table('audit_log')
                ->whereIn('action', ['clergy.access_grant.backfill', 'clergy.registration_moderate.backfill'])
                ->countAllResults());

            $refl->setValue(null, []);
            foreach ([
                ['apply=maybe' => null],
                ['apply' => 'invalid'],
                ['apply=' => null],
            ] as $invalidParams) {
                ob_start();
                try {
                    $exitInvalid = $command->run($invalidParams);
                } finally {
                    ob_end_clean();
                }
                self::assertSame(EXIT_ERROR, $exitInvalid);
            }

            self::assertSame(0, $this->db->table('clergy_access_grant')
                ->where('user_id', $rectorUser)
                ->where('permission', 'registration.moderate')
                ->countAllResults());
            self::assertSame(0, $this->db->table('audit_log')
                ->whereIn('action', ['clergy.access_grant.backfill', 'clergy.registration_moderate.backfill'])
                ->countAllResults());

            ob_start();
            try {
                $exitTrue = $command->run(['apply=true' => null]);
            } finally {
                ob_end_clean();
            }
            self::assertSame(EXIT_SUCCESS, $exitTrue);
            self::assertSame(1, $this->db->table('clergy_access_grant')
                ->where('user_id', $rectorUser)
                ->where('permission', 'registration.moderate')
                ->countAllResults());
            self::assertSame(1, $this->db->table('auth_permissions_users')
                ->where('user_id', $rectorUser)
                ->where('permission', 'registration.moderate')
                ->countAllResults());
            self::assertSame(1, $this->db->table('audit_log')
                ->where('action', 'clergy.access_grant.backfill')
                ->countAllResults());
        } finally {
            $refl->setValue(null, $prevOptions);
        }
    }

    public function testConsultationWithoutEligibleDiocesanRecipientsWarnsAndPreservesNote(): void
    {
        [$dioceseId, $parishId, , , $reviewerId] = $this->seedHierarchyAndReviewer();
        [$rectorUser, $rectorPos] = $this->createApprovedParishCleric($dioceseId, $parishId, 'rector', 1, 'resident', true, '2026-01-01', null, $reviewerId);
        $this->insertRow('clergy_access_grant', [
            'user_id'            => $rectorUser,
            'permission'         => 'pastoral.parish.view',
            'scope_type'         => 'parish',
            'scope_id'           => $parishId,
            'source_position_id' => $rectorPos,
            'grant_type'         => 'office',
            'granted_by_user_id' => $reviewerId,
            'starts_at'          => '2026-01-01 00:00:00',
            'created_at'         => date('Y-m-d H:i:s'),
        ]);
        (new ClergyReviewService($this->db))->backfillRegistrationModerate(true);

        $req1 = $this->createApplicantRequest($parishId, $dioceseId, 'member');
        $req2 = $this->createApplicantRequest($parishId, $dioceseId, 'member');
        $req3 = $this->createApplicantRequest($parishId, $dioceseId, 'member');

        $this->injectAuth($rectorUser, ['member.view', 'pastoral.parish.view', 'registration.moderate'], ['clergy']);
        session()->set('operational_parish_id', $parishId);

        $request = service('request');
        $request->setMethod('post');
        $controller = new RegistrationRequests();
        $controller->initController($request, service('response'), service('logger'));

        // 1. Single-request consultation with zero diocesan admins -> warning, note & pending status preserved
        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', ['escalate_notes' => 'Need chancellor guidance']);
        $controller->escalate($req1['reqId']);
        self::assertNull(session()->getFlashdata('error'), (string) session()->getFlashdata('error'));
        $row1 = $this->db->table('user_registration_requests')->where('id', $req1['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($row1['status'] ?? ''));
        self::assertSame('Need chancellor guidance', (string) ($row1['review_notes'] ?? ''));
        self::assertSame(lang('Diocesan.registrationConsultationNotDelivered'), session()->getFlashdata('warning'));
        self::assertNull(session()->getFlashdata('success'));

        // 2. Bulk consultation with zero diocesan admins -> warning, notes & pending status preserved
        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', [
            'bulk_action'    => 'escalate',
            'request_ids'    => [$req2['reqId'], $req3['reqId']],
            'escalate_notes' => 'Batch consultation note',
        ]);
        $controller->bulkAction();
        foreach ([$req2['reqId'], $req3['reqId']] as $id) {
            $row = $this->db->table('user_registration_requests')->where('id', $id)->get()->getRowArray();
            self::assertSame('pending_review', (string) ($row['status'] ?? ''));
            self::assertSame('Batch consultation note', (string) ($row['review_notes'] ?? ''));
        }
        self::assertSame(lang('Diocesan.bulkConsultationNotDelivered', [2]), session()->getFlashdata('warning'));
        self::assertNull(session()->getFlashdata('success'));

        // 3. Partial bulk consultation with zero diocesan admins -> partial-not-delivered warning
        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', [
            'bulk_action'    => 'escalate',
            'request_ids'    => [$req1['reqId'], 9999999],
            'escalate_notes' => 'Partial batch note',
        ]);
        $controller->bulkAction();
        $row1After = $this->db->table('user_registration_requests')->where('id', $req1['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($row1After['status'] ?? ''));
        self::assertSame('Partial batch note', (string) ($row1After['review_notes'] ?? ''));
        self::assertSame(lang('Diocesan.bulkConsultationPartialNotDelivered', [1, 2]), session()->getFlashdata('warning'));
        self::assertNull(session()->getFlashdata('success'));

        // 4. When at least one diocesan admin receives the email -> success flashdata
        $deliveredController = new class extends RegistrationRequests {
            protected function registrationNotificationService(): \App\Services\RegistrationNotificationService
            {
                return new class extends \App\Services\RegistrationNotificationService {
                    public function notifyDiocesanConsultation(
                        int $parishId,
                        array $requesterNames,
                        string $moderatorNote,
                        int $actorUserId,
                        ?int $targetUserId = null,
                        ?string $profileTable = 'profile'
                    ): int {
                        return 1;
                    }
                };
            }
        };
        $deliveredController->initController($request, service('response'), service('logger'));

        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', ['escalate_notes' => 'Delivered single note']);
        $deliveredController->escalate($req1['reqId']);
        self::assertSame(lang('Diocesan.registrationConsultationSent'), session()->getFlashdata('success'));
        self::assertNull(session()->getFlashdata('warning'));

        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', [
            'bulk_action'    => 'escalate',
            'request_ids'    => [$req2['reqId']],
            'escalate_notes' => 'Delivered bulk note',
        ]);
        $deliveredController->bulkAction();
        self::assertSame(lang('Diocesan.bulkEscalatedSuccess', [1]), session()->getFlashdata('success'));
        self::assertNull(session()->getFlashdata('warning'));

        // Bulk consultation with at least one delivered recipient must write
        // per-request delivery audit rows (same granularity as the single endpoint).
        $deliveryAudit = $this->db->table('parish_role_audit_log')
            ->where('target_user_id', $req2['userId'])
            ->where('action', 'registration_consultation_notification_sent')
            ->get()->getRowArray();
        self::assertNotNull($deliveryAudit, 'Bulk consultation must audit delivery per consulted request.');
    }

    public function testOverlongBanReasonAndConsultationNotesAreRejectedWithoutSilentTruncation(): void
    {
        [$dioceseId, $parishId, , , $reviewerId] = $this->seedHierarchyAndReviewer();
        [$rectorUser, $rectorPos] = $this->createApprovedParishCleric($dioceseId, $parishId, 'rector', 1, 'resident', true, '2026-01-01', null, $reviewerId);
        $this->insertRow('clergy_access_grant', [
            'user_id'            => $rectorUser,
            'permission'         => 'pastoral.parish.view',
            'scope_type'         => 'parish',
            'scope_id'           => $parishId,
            'source_position_id' => $rectorPos,
            'grant_type'         => 'office',
            'granted_by_user_id' => $reviewerId,
            'starts_at'          => '2026-01-01 00:00:00',
            'created_at'         => date('Y-m-d H:i:s'),
        ]);
        (new ClergyReviewService($this->db))->backfillRegistrationModerate(true);

        $req = $this->createApplicantRequest($parishId, $dioceseId, 'member');
        $this->injectAuth($rectorUser, ['member.view', 'pastoral.parish.view', 'registration.moderate'], ['clergy']);
        session()->set('operational_parish_id', $parishId);

        $request = service('request');
        $request->setMethod('post');
        $controller = new RegistrationRequests();
        $controller->initController($request, service('response'), service('logger'));

        $overlong = str_repeat('a', 1001);
        $expectedErr = lang('Diocesan.moderationNoteTooLong', [1000]);

        // 1. Overlong ban reason rejected (single + bulk) without mutating status or truncating
        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', ['ban_reason' => $overlong]);
        $controller->ban($req['reqId']);
        self::assertSame($expectedErr, session()->getFlashdata('error'));
        $row = $this->db->table('user_registration_requests')->where('id', $req['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($row['status'] ?? ''));
        self::assertNull($row['review_notes']);

        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', [
            'bulk_action' => 'ban',
            'request_ids' => [$req['reqId']],
            'ban_reason'  => $overlong,
        ]);
        $controller->bulkAction();
        self::assertSame($expectedErr, session()->getFlashdata('error'));
        $row = $this->db->table('user_registration_requests')->where('id', $req['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($row['status'] ?? ''));
        self::assertNull($row['review_notes']);

        // 2. Overlong consultation note rejected (single + bulk) without mutating or truncating
        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', ['escalate_notes' => $overlong]);
        $controller->escalate($req['reqId']);
        self::assertSame($expectedErr, session()->getFlashdata('error'));
        $row = $this->db->table('user_registration_requests')->where('id', $req['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($row['status'] ?? ''));
        self::assertNull($row['review_notes']);

        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', [
            'bulk_action'    => 'escalate',
            'request_ids'    => [$req['reqId']],
            'escalate_notes' => $overlong,
        ]);
        $controller->bulkAction();
        self::assertSame($expectedErr, session()->getFlashdata('error'));
        $row = $this->db->table('user_registration_requests')->where('id', $req['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($row['status'] ?? ''));
        self::assertNull($row['review_notes']);

        // 3. Exact 1000-char ban reason succeeds and stores all 1000 characters intact
        $exactLimit = str_repeat('b', 1000);
        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', ['ban_reason' => $exactLimit]);
        $controller->ban($req['reqId']);
        self::assertNull(session()->getFlashdata('error'));
        $row = $this->db->table('user_registration_requests')->where('id', $req['reqId'])->get()->getRowArray();
        self::assertSame('banned', (string) ($row['status'] ?? ''));
        self::assertSame($exactLimit, (string) ($row['review_notes'] ?? ''));

        // 4. Client-side enforcement: submit-time validation plus native maxlength caps for both ban and escalate
        $script = file_get_contents(ROOTPATH . 'Clergy/Views/People/_scripts_pending.php');
        self::assertNotFalse($script);
        self::assertStringContainsString('const maxNoteLength = 1000;', $script);
        self::assertStringContainsString('noteTooLongMsg', $script);
        // Bootstrap-modal submit-time validation rejects overlong notes for both actions
        self::assertGreaterThanOrEqual(2, substr_count($script, 'setCustomValidity(noteTooLongMsg)'));

        // Modal textareas natively cap input at the note limit
        $modal = file_get_contents(ROOTPATH . 'Clergy/Views/People/_index_pending.php');
        self::assertNotFalse($modal);
        self::assertGreaterThanOrEqual(2, substr_count($modal, 'maxlength="1000"'));
    }

    public function testBulkActionAndSingleActionsUseCi4ValidationAndRejectMalformedPayloads(): void
    {
        [$dioceseId, $parishId, , , $reviewerId] = $this->seedHierarchyAndReviewer();
        [$rectorUser, $rectorPos] = $this->createApprovedParishCleric($dioceseId, $parishId, 'rector', 1, 'resident', true, '2026-01-01', null, $reviewerId);
        $this->insertRow('clergy_access_grant', [
            'user_id'            => $rectorUser,
            'permission'         => 'pastoral.parish.view',
            'scope_type'         => 'parish',
            'scope_id'           => $parishId,
            'source_position_id' => $rectorPos,
            'grant_type'         => 'office',
            'granted_by_user_id' => $reviewerId,
            'starts_at'          => '2026-01-01 00:00:00',
            'created_at'         => date('Y-m-d H:i:s'),
        ]);
        (new ClergyReviewService($this->db))->backfillRegistrationModerate(true);

        $req = $this->createApplicantRequest($parishId, $dioceseId, 'member');
        $this->injectAuth($rectorUser, ['member.view', 'pastoral.parish.view', 'registration.moderate'], ['clergy']);
        session()->set('operational_parish_id', $parishId);

        $request = service('request');
        $request->setMethod('post');
        $controller = new RegistrationRequests();
        $controller->initController($request, service('response'), service('logger'));

        // 1. Invalid request_ids rejected cleanly
        foreach ([['0'], ['abc'], [['nested']]] as $badIds) {
            session()->remove(['success', 'warning', 'error']);
            $request->setGlobal('post', [
                'bulk_action' => 'approve',
                'request_ids' => $badIds,
            ]);
            $controller->bulkAction();
            self::assertSame(lang('Diocesan.noPendingRegistrations'), session()->getFlashdata('error'));
        }

        // 2. Invalid bulk_action rejected cleanly (including array payload)
        foreach (['promote', ['approve']] as $badAction) {
            session()->remove(['success', 'warning', 'error']);
            $request->setGlobal('post', [
                'bulk_action' => $badAction,
                'request_ids' => [(string) $req['reqId']],
            ]);
            $controller->bulkAction();
            self::assertSame(lang('Diocesan.invalidBulkAction'), session()->getFlashdata('error'));
        }

        // 3. Array ban_reason rejected cleanly in both bulkAction() and ban()
        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', [
            'bulk_action' => 'ban',
            'request_ids' => [(string) $req['reqId']],
            'ban_reason'  => ['malformed'],
        ]);
        $controller->bulkAction();
        self::assertSame(lang('Diocesan.banReasonRequired'), session()->getFlashdata('error'));

        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', ['ban_reason' => ['malformed']]);
        $controller->ban($req['reqId']);
        self::assertSame(lang('Diocesan.banReasonRequired'), session()->getFlashdata('error'));

        // 4. Array escalate_notes rejected cleanly in both bulkAction() and escalate()
        $expectedTooLong = lang('Diocesan.moderationNoteTooLong', [1000]);
        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', [
            'bulk_action'    => 'escalate',
            'request_ids'    => [(string) $req['reqId']],
            'escalate_notes' => ['malformed'],
        ]);
        $controller->bulkAction();
        self::assertSame($expectedTooLong, session()->getFlashdata('error'));

        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', ['escalate_notes' => ['malformed']]);
        $controller->escalate($req['reqId']);
        self::assertSame($expectedTooLong, session()->getFlashdata('error'));

        // 5. Malformed moderation_parish_id rejected cleanly by CI4 Validation on single actions
        foreach (['0', 'abc', ['1']] as $badModParish) {
            session()->remove(['success', 'warning', 'error']);
            $request->setGlobal('post', ['moderation_parish_id' => $badModParish]);
            $controller->approve($req['reqId']);
            self::assertSame(lang('Diocesan.accessDeniedDiocesanAdmin'), session()->getFlashdata('error'));

            session()->remove(['success', 'warning', 'error']);
            $request->setGlobal('post', ['moderation_parish_id' => $badModParish]);
            $controller->dismiss($req['reqId']);
            self::assertSame(lang('Diocesan.accessDeniedDiocesanAdmin'), session()->getFlashdata('error'));
        }

        $row = $this->db->table('user_registration_requests')->where('id', $req['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($row['status'] ?? ''));
        self::assertNull($row['review_notes']);
    }

    public function testMultiAppointmentClergyCanModerateSecondParishWithoutWideningUnauthorizedParishes(): void
    {
        [$dioceseId, $parish1, , $parish2, $reviewerId] = $this->seedHierarchyAndReviewer();
        $parish3 = $this->insertRow('parish', ['diocese_id' => $dioceseId, 'name' => 'St. John Unauthorized', 'congregation_type' => 'parish']);

        // Appoint Priest P to BOTH $parish1 (rector) and $parish2 (vicar), NOT $parish3
        [$priestUser, $priestPerson] = $this->createClergyUser($dioceseId, 'resident', true);
        $pos1 = $this->insertRow('leadership_position', [
            'user_id' => $priestUser, 'person_id' => $priestPerson, 'scope_type' => 'parish', 'parish_id' => $parish1,
            'role_code' => 'rector', 'title' => 'Rector', 'role_category' => 'clergy', 'pastoral_in_charge' => 1,
            'active' => 1, 'started_at' => '2026-01-01', 'approved_by_user_id' => $reviewerId,
            'approved_at' => date('Y-m-d H:i:s'), 'approval_evidence_reference' => 'ev-p1',
        ]);
        $pos2 = $this->insertRow('leadership_position', [
            'user_id' => $priestUser, 'person_id' => $priestPerson, 'scope_type' => 'parish', 'parish_id' => $parish2,
            'role_code' => 'vicar', 'title' => 'Vicar', 'role_category' => 'clergy', 'pastoral_in_charge' => 1,
            'active' => 1, 'started_at' => '2026-02-01', 'approved_by_user_id' => $reviewerId,
            'approved_at' => date('Y-m-d H:i:s'), 'approval_evidence_reference' => 'ev-p2',
        ]);
        $this->insertRow('clergy_access_grant', [
            'user_id' => $priestUser, 'permission' => 'pastoral.parish.view', 'scope_type' => 'parish',
            'scope_id' => $parish1, 'source_position_id' => $pos1, 'grant_type' => 'office',
            'granted_by_user_id' => $reviewerId, 'starts_at' => '2026-01-01 00:00:00', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->insertRow('clergy_access_grant', [
            'user_id' => $priestUser, 'permission' => 'pastoral.parish.view', 'scope_type' => 'parish',
            'scope_id' => $parish2, 'source_position_id' => $pos2, 'grant_type' => 'office',
            'granted_by_user_id' => $reviewerId, 'starts_at' => '2026-02-01 00:00:00', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        (new ClergyReviewService($this->db))->backfillRegistrationModerate(true);

        $this->injectAuth($priestUser, ['member.view', 'pastoral.parish.view', 'registration.moderate'], ['clergy']);
        session()->set('operational_parish_id', $parish1);

        $authSvc = new ClergyAuthorizationService($this->db);
        $authorized = $authSvc->authorizedParishIdsForPermission($priestUser, 'registration.moderate');
        self::assertSame([$parish1, $parish2], $authorized);
        self::assertNotContains($parish3, $authorized);

        $reqMark1 = $this->createApplicantRequest($parish2, $dioceseId, 'member');
        $reqMark2 = $this->createApplicantRequest($parish2, $dioceseId, 'member');
        $reqJohn  = $this->createApplicantRequest($parish3, $dioceseId, 'member');

        $request = service('request');
        $request->setMethod('post');
        $controller = new RegistrationRequests();
        $controller->initController($request, service('response'), service('logger'));

        // 1. Single approve at second parish ($parish2) while operational parish is $parish1
        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', ['moderation_parish_id' => (string) $parish2]);
        $controller->approve($reqMark1['reqId']);
        self::assertNull(session()->getFlashdata('error'), (string) session()->getFlashdata('error'));
        $mark1Row = $this->db->table('user_registration_requests')->where('id', $reqMark1['reqId'])->get()->getRowArray();
        self::assertSame('approved', (string) ($mark1Row['status'] ?? ''));

        // 2. Bulk dismiss at second parish ($parish2)
        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', [
            'bulk_action'          => 'dismiss',
            'request_ids'          => [(string) $reqMark2['reqId']],
            'moderation_parish_id' => (string) $parish2,
        ]);
        $controller->bulkAction();
        self::assertNull(session()->getFlashdata('error'), (string) session()->getFlashdata('error'));
        $mark2Row = $this->db->table('user_registration_requests')->where('id', $reqMark2['reqId'])->get()->getRowArray();
        self::assertSame('dismissed', (string) ($mark2Row['status'] ?? ''));

        // 3. Forged moderation_parish_id for unauthorized $parish3 is denied
        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', ['moderation_parish_id' => (string) $parish3]);
        $controller->approve($reqJohn['reqId']);
        self::assertSame(lang('Diocesan.accessDeniedDiocesanAdmin'), session()->getFlashdata('error'));
        $johnRow = $this->db->table('user_registration_requests')->where('id', $reqJohn['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($johnRow['status'] ?? ''));

        // 4. Request from $parish3 submitted under $parish2 scope is rejected by scope check
        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', ['moderation_parish_id' => (string) $parish2]);
        $controller->approve($reqJohn['reqId']);
        self::assertSame(lang('Diocesan.requestOutsideDioceseScope'), session()->getFlashdata('error'));
        $johnRow2 = $this->db->table('user_registration_requests')->where('id', $reqJohn['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($johnRow2['status'] ?? ''));

        // 5. A parishadmin at $parish1 cannot forge moderation_parish_id for $parish2
        $paUser = $this->insertRow('users', ['username' => 'pa.single.' . uniqid(), 'active' => 1]);
        $this->insertRow('auth_groups_users', ['user_id' => $paUser, 'group' => 'parishadmin', 'created_at' => date('Y-m-d H:i:s')]);
        $this->insertRow('profile', ['user_id' => $paUser, 'parish_id' => $parish1, 'portal_access' => 'enabled']);
        $this->injectAuth($paUser, ['member.view', 'registration.moderate'], ['parishadmin']);
        session()->set('operational_parish_id', $parish1);

        $reqMark3 = $this->createApplicantRequest($parish2, $dioceseId, 'member');
        $paController = new RegistrationRequests();
        $paController->initController($request, service('response'), service('logger'));
        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', ['moderation_parish_id' => (string) $parish2]);
        $paController->approve($reqMark3['reqId']);
        self::assertSame(lang('Diocesan.accessDeniedDiocesanAdmin'), session()->getFlashdata('error'));
        $mark3Row = $this->db->table('user_registration_requests')->where('id', $reqMark3['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($mark3Row['status'] ?? ''));
    }

    public function testSoftDeletedSecondaryParishIsExcludedFromModeratableParishesAndActions(): void
    {
        [$dioceseId, $parish1, , $parish2, $reviewerId] = $this->seedHierarchyAndReviewer();

        [$priestUser, $priestPerson] = $this->createClergyUser($dioceseId, 'resident', true);
        $pos1 = $this->insertRow('leadership_position', [
            'user_id' => $priestUser, 'person_id' => $priestPerson, 'scope_type' => 'parish', 'parish_id' => $parish1,
            'role_code' => 'rector', 'title' => 'Rector', 'role_category' => 'clergy', 'pastoral_in_charge' => 1,
            'active' => 1, 'started_at' => '2026-01-01', 'approved_by_user_id' => $reviewerId,
            'approved_at' => date('Y-m-d H:i:s'), 'approval_evidence_reference' => 'ev-sd-1',
        ]);
        $pos2 = $this->insertRow('leadership_position', [
            'user_id' => $priestUser, 'person_id' => $priestPerson, 'scope_type' => 'parish', 'parish_id' => $parish2,
            'role_code' => 'vicar', 'title' => 'Vicar', 'role_category' => 'clergy', 'pastoral_in_charge' => 1,
            'active' => 1, 'started_at' => '2026-02-01', 'approved_by_user_id' => $reviewerId,
            'approved_at' => date('Y-m-d H:i:s'), 'approval_evidence_reference' => 'ev-sd-2',
        ]);
        $this->insertRow('clergy_access_grant', [
            'user_id' => $priestUser, 'permission' => 'pastoral.parish.view', 'scope_type' => 'parish',
            'scope_id' => $parish1, 'source_position_id' => $pos1, 'grant_type' => 'office',
            'granted_by_user_id' => $reviewerId, 'starts_at' => '2026-01-01 00:00:00', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->insertRow('clergy_access_grant', [
            'user_id' => $priestUser, 'permission' => 'pastoral.parish.view', 'scope_type' => 'parish',
            'scope_id' => $parish2, 'source_position_id' => $pos2, 'grant_type' => 'office',
            'granted_by_user_id' => $reviewerId, 'starts_at' => '2026-02-01 00:00:00', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        (new ClergyReviewService($this->db))->backfillRegistrationModerate(true);

        $reqDeleted = $this->createApplicantRequest($parish2, $dioceseId, 'member');

        // Soft-delete secondary parish while leaving the office grant and pending request intact
        $this->db->table('parish')->where('id', $parish2)->update(['deleted_at' => date('Y-m-d H:i:s')]);

        $this->injectAuth($priestUser, ['member.view', 'pastoral.parish.view', 'registration.moderate'], ['clergy']);
        session()->set('operational_parish_id', $parish1);

        $request = service('request');
        $request->setMethod('get');
        $request->setGlobal('get', ['moderation_parish_id' => (string) $parish2]);

        $probeController = new class extends RegistrationRequests {
            /** @return list<int> */
            public function moderatableParishes(): array
            {
                return $this->resolveModeratableParishIds();
            }
        };
        $probeController->initController($request, service('response'), service('logger'));

        self::assertSame([$parish1], $probeController->moderatableParishes());

        // Attempting to moderate the soft-deleted parish is denied and leaves the request untouched
        $request->setMethod('post');
        $request->setGlobal('post', ['moderation_parish_id' => (string) $parish2]);
        session()->remove(['success', 'warning', 'error']);
        $probeController->approve($reqDeleted['reqId']);
        self::assertSame(lang('Diocesan.accessDeniedDiocesanAdmin'), session()->getFlashdata('error'));
        $reqRow = $this->db->table('user_registration_requests')->where('id', $reqDeleted['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($reqRow['status'] ?? ''));

        // People::index() excludes the soft-deleted parish from the switcher and badge count
        $peopleRequest = service('request');
        $peopleRequest->setMethod('get');
        $peopleRequest->setGlobal('get', ['moderation_parish_id' => (string) $parish2]);
        $peopleController = new \Clergy\Controllers\People();
        $peopleController->initController($peopleRequest, service('response'), service('logger'));
        $html = $peopleController->index();
        self::assertIsString($html);
        self::assertStringNotContainsString('Mission Backfill', $html);
        self::assertStringNotContainsString('id="pendingRegistrationsCard"', $html);
        self::assertStringNotContainsString('href="#pendingRegistrationsCard"', $html);
    }

    public function testDualParishAdminWithSecondParishClergyOfficeCannotDeleteInOfficeOnlyParish(): void
    {
        [$dioceseId, $parish1, , $parish2, $reviewerId] = $this->seedHierarchyAndReviewer();

        // Dual user: parishadmin at $parish1 (with member.delete), plus verified vicar office at $parish2
        [$dualUser, $dualPerson] = $this->createClergyUser($dioceseId, 'resident', true);
        $this->db->table('profile')->where('user_id', $dualUser)->update(['parish_id' => $parish1]);
        $this->insertRow('auth_groups_users', ['user_id' => $dualUser, 'group' => 'parishadmin', 'created_at' => date('Y-m-d H:i:s')]);
        $pos2 = $this->insertRow('leadership_position', [
            'user_id' => $dualUser, 'person_id' => $dualPerson, 'scope_type' => 'parish', 'parish_id' => $parish2,
            'role_code' => 'vicar', 'title' => 'Vicar', 'role_category' => 'clergy', 'pastoral_in_charge' => 1,
            'active' => 1, 'started_at' => '2026-02-01', 'approved_by_user_id' => $reviewerId,
            'approved_at' => date('Y-m-d H:i:s'), 'approval_evidence_reference' => 'ev-dual-del',
        ]);
        $this->insertRow('clergy_access_grant', [
            'user_id' => $dualUser, 'permission' => 'pastoral.parish.view', 'scope_type' => 'parish',
            'scope_id' => $parish2, 'source_position_id' => $pos2, 'grant_type' => 'office',
            'granted_by_user_id' => $reviewerId, 'starts_at' => '2026-02-01 00:00:00', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        (new ClergyReviewService($this->db))->backfillRegistrationModerate(true);

        $reqA  = $this->createApplicantRequest($parish1, $dioceseId, 'member');
        $reqB1 = $this->createApplicantRequest($parish2, $dioceseId, 'member');
        $reqB2 = $this->createApplicantRequest($parish2, $dioceseId, 'member');
        $reqB3 = $this->createApplicantRequest($parish2, $dioceseId, 'member');

        $this->injectAuth($dualUser, ['member.view', 'member.edit', 'member.delete', 'pastoral.parish.view', 'registration.moderate'], ['parishadmin', 'clergy']);
        session()->set('operational_parish_id', $parish1);

        $request = service('request');
        $request->setMethod('post');
        $controller = new RegistrationRequests();
        $controller->initController($request, service('response'), service('logger'));

        // 1. Single delete at office-only $parish2 is forbidden even though user holds member.delete
        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', ['moderation_parish_id' => (string) $parish2]);
        $controller->delete($reqB1['reqId']);
        self::assertSame(lang('App.errorForbidden'), session()->getFlashdata('error'));
        self::assertNotNull($this->db->table('user_registration_requests')->where('id', $reqB1['reqId'])->get()->getRowArray());
        self::assertNotNull($this->db->table('users')->where('id', $reqB1['userId'])->get()->getRowArray());

        // 2. Bulk delete at office-only $parish2 is forbidden
        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', [
            'bulk_action'          => 'delete',
            'request_ids'          => [(string) $reqB2['reqId']],
            'moderation_parish_id' => (string) $parish2,
        ]);
        $controller->bulkAction();
        self::assertSame(lang('App.errorForbidden'), session()->getFlashdata('error'));
        self::assertNotNull($this->db->table('user_registration_requests')->where('id', $reqB2['reqId'])->get()->getRowArray());
        self::assertNotNull($this->db->table('users')->where('id', $reqB2['userId'])->get()->getRowArray());

        // 3. Approve at office-only $parish2 still succeeds
        session()->remove(['success', 'warning', 'error']);
        $request->setGlobal('post', ['moderation_parish_id' => (string) $parish2]);
        $controller->approve($reqB3['reqId']);
        self::assertNull(session()->getFlashdata('error'), (string) session()->getFlashdata('error'));
        $b3Row = $this->db->table('user_registration_requests')->where('id', $reqB3['reqId'])->get()->getRowArray();
        self::assertSame('approved', (string) ($b3Row['status'] ?? ''));

        // 4. People::index() hides Delete button for office-only $parish2, shows it for admin $parish1
        $peopleReq = service('request');
        $peopleReq->setMethod('get');
        $peopleReq->setGlobal('get', ['moderation_parish_id' => (string) $parish2]);
        $peopleController = new \Clergy\Controllers\People();
        $peopleController->initController($peopleReq, service('response'), service('logger'));
        $htmlParish2 = $peopleController->index();
        self::assertIsString($htmlParish2);
        self::assertStringNotContainsString('data-action="delete"', $htmlParish2);

        $peopleReq->setGlobal('get', ['moderation_parish_id' => (string) $parish1]);
        $peopleController2 = new \Clergy\Controllers\People();
        $peopleController2->initController($peopleReq, service('response'), service('logger'));
        $htmlParish1 = $peopleController2->index();
        self::assertIsString($htmlParish1);
        self::assertStringContainsString('data-action="delete"', $htmlParish1);

        // 5. Single delete at admin $parish1 succeeds
        $request->setMethod('post');
        $request->setGlobal('post', ['moderation_parish_id' => (string) $parish1]);
        session()->remove(['success', 'warning', 'error']);
        $controller->delete($reqA['reqId']);
        self::assertNull(session()->getFlashdata('error'), (string) session()->getFlashdata('error'));
        self::assertNull($this->db->table('user_registration_requests')->where('id', $reqA['reqId'])->get()->getRowArray());
    }

    private function seedHierarchyAndReviewer(): array
    {
        $provinceId  = $this->insertRow('province', ['name' => 'Prov Backfill', 'province_number' => 'PB']);
        $dioceseId   = $this->insertRow('diocese', ['province_id' => $provinceId, 'name' => 'Diocese Backfill']);
        $parishId    = $this->insertRow('parish', ['diocese_id' => $dioceseId, 'name' => 'Parish Backfill', 'congregation_type' => 'parish']);
        $cathedralId = $this->insertRow('parish', ['diocese_id' => $dioceseId, 'name' => 'Cathedral Backfill', 'congregation_type' => 'cathedral']);
        $missionId   = $this->insertRow('parish', ['diocese_id' => $dioceseId, 'name' => 'Mission Backfill', 'congregation_type' => 'mission']);
        $reviewerId  = $this->insertRow('users', ['username' => 'bishop.reviewer.' . uniqid(), 'active' => 1]);

        return [$dioceseId, $parishId, $cathedralId, $missionId, $reviewerId];
    }

    private function createClergyUser(int $dioceseId, string $standingCode, bool $portalEnabled): array
    {
        $personId = $this->insertRow('person', ['first_name' => 'Cleric', 'last_name' => 'Test']);
        $userId   = $this->insertRow('users', ['username' => 'cleric.' . uniqid(), 'active' => 1]);
        $this->insertRow('auth_identities', ['user_id' => $userId, 'type' => 'email_password', 'secret' => 'cleric.' . uniqid() . '@example.org']);
        $this->insertRow('user_person', ['user_id' => $userId, 'person_id' => $personId, 'is_primary' => 1]);
        $this->insertRow('profile', ['user_id' => $userId, 'person_id' => $personId, 'diocese_id' => $dioceseId, 'portal_access' => $portalEnabled ? 'enabled' : 'invited']);
        $this->insertRow('clergy_ordination', [
            'person_id' => $personId, 'order_code' => 'priest', 'verification_status' => 'verified',
            'verified_by_user_id' => 999, 'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $this->insertRow('clergy_canonical_status', [
            'person_id' => $personId, 'diocese_id' => $dioceseId,
            'status_code' => $standingCode, 'effective_from' => date('Y-m-d', strtotime('-1 month')),
        ]);

        return [$userId, $personId];
    }

    private function createApprovedParishCleric(
        int $dioceseId,
        int $parishId,
        string $roleCode,
        int $pastoralInCharge,
        string $standingCode,
        bool $portalEnabled,
        string $startedAt,
        ?string $endedAt,
        int $reviewerId
    ): array {
        [$userId, $personId] = $this->createClergyUser($dioceseId, $standingCode, $portalEnabled);
        $positionId = $this->insertRow('leadership_position', [
            'user_id'                     => $userId,
            'person_id'                   => $personId,
            'scope_type'                  => 'parish',
            'parish_id'                   => $parishId,
            'role_code'                   => $roleCode,
            'title'                       => ucfirst($roleCode),
            'role_category'               => 'clergy',
            'pastoral_in_charge'          => $pastoralInCharge,
            'active'                      => 1,
            'started_at'                  => $startedAt,
            'ended_at'                    => $endedAt,
            'approved_by_user_id'         => $reviewerId,
            'approved_at'                 => date('Y-m-d H:i:s'),
            'approval_evidence_reference' => 'ev-' . uniqid(),
        ]);

        return [$userId, $positionId];
    }

    private function createApplicantRequest(int $parishId, int $dioceseId, string $requestedRole): array
    {
        $provinceRow = $this->db->table('diocese')->select('province_id')->where('id', $dioceseId)->get()->getRowArray();
        $provinceId = (int) ($provinceRow['province_id'] ?? 1);
        $userId = $this->insertRow('users', ['username' => 'app.' . uniqid(), 'active' => 1]);
        $this->insertRow('profile', ['user_id' => $userId, 'first_name' => 'App', 'last_name' => 'User']);
        $reqId = $this->insertRow('user_registration_requests', [
            'user_id'             => $userId,
            'province_id'         => $provinceId,
            'diocese_id'          => $dioceseId,
            'requested_parish_id' => $parishId,
            'status'              => 'pending_review',
            'requested_role'      => $requestedRole,
            'created_at'          => date('Y-m-d H:i:s'),
            'updated_at'          => date('Y-m-d H:i:s'),
        ]);

        return ['userId' => $userId, 'reqId' => $reqId];
    }

    private function injectAuth(int $userId, array $permissions, array $groups): void
    {
        $fakeUser = new class($userId, $permissions, $groups) extends User {
            public function __construct(
                private int $uid,
                private array $perms,
                private array $grps
            ) {
                parent::__construct(['id' => $uid, 'username' => 'u.' . $uid, 'active' => 1]);
            }

            public function can(string ...$permissions): bool
            {
                foreach ($permissions as $perm) {
                    if (in_array($perm, $this->perms, true)) {
                        return true;
                    }
                }
                return false;
            }

            public function inGroup(string ...$groups): bool
            {
                foreach ($groups as $grp) {
                    if (in_array($grp, $this->grps, true)) {
                        return true;
                    }
                }
                return false;
            }
        };

        $auth = new class(config('Auth'), $fakeUser, $userId) extends Auth {
            public function __construct($config, private User $fakeUser, private int $uid)
            {
                parent::__construct($config);
            }

            public function setAuthenticator(?string $alias = null): self
            {
                return $this;
            }

            public function loggedIn(): bool
            {
                return true;
            }

            public function id(): ?int
            {
                return $this->uid;
            }

            public function user(): ?User
            {
                return $this->fakeUser;
            }
        };

        Services::injectMock('auth', $auth);
    }

    private function ensureRegistrationRequestsTable(): void
    {
        if ($this->db->tableExists('user_registration_requests')) {
            return;
        }

        $table = $this->db->protectIdentifiers('user_registration_requests', true, false);
        $this->db->query("CREATE TABLE IF NOT EXISTS {$table} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            province_id INTEGER NULL,
            diocese_id INTEGER NULL,
            parish_id INTEGER NULL,
            requested_parish_id INTEGER NULL,
            status TEXT NOT NULL DEFAULT 'pending_profile',
            requested_role TEXT NULL DEFAULT 'member',
            reviewed_by INTEGER NULL,
            review_notes TEXT NULL,
            profile_completed_at TEXT NULL,
            reviewed_at TEXT NULL,
            created_at TEXT NULL,
            updated_at TEXT NULL
        )");
    }

    private function ensureParishRoleAuditLogTable(): void
    {
        if ($this->db->tableExists('parish_role_audit_log')) {
            return;
        }

        $table = $this->db->protectIdentifiers('parish_role_audit_log', true, false);
        $this->db->query("CREATE TABLE IF NOT EXISTS {$table} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            parish_id INTEGER NULL,
            actor_user_id INTEGER NOT NULL,
            target_user_id INTEGER NOT NULL,
            action TEXT NOT NULL,
            role TEXT NULL,
            details TEXT NULL,
            created_at TEXT NULL
        )");
    }

    private function insertRow(string $table, array $data): int
    {
        $this->db->table($table)->insert($data);
        $id = (int) $this->db->insertID();
        $this->created[$table][] = $id;
        return $id;
    }
}
