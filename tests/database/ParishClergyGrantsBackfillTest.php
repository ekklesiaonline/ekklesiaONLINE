<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Commands\ProvisionParishClergyGrants;
use App\Services\ClergyGrantReconciliationService;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\StreamFilterTrait;
use Config\Services;
use Tests\Support\Database\CanonicalTestSchema;

/**
 * Regression coverage for clergy:provision-parish-clergy-grants.
 *
 * The command backfills the five parish-charge capabilities introduced for
 * register, sacrament, and finance oversight access. Its safety contract is:
 * dry-run purity, original office-approval provenance, explicit revocation
 * safety, idempotent reruns, audit emission strictly after commit, and atomic
 * batches per permission rather than one all-five transaction.
 *
 * @internal
 */
final class ParishClergyGrantsBackfillTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use StreamFilterTrait;

    protected $migrate = true;
    protected $refresh = true;

    /** @var list<string> */
    private const PERMISSIONS = [
        'parish.register.edit',
        'parish.sacrament.edit',
        'finance.report.view',
        'budget.view',
        'fund.view',
    ];

    private string $previousDefaultGroup = 'default';

    protected function setUp(): void
    {
        parent::setUp();
        $databaseConfig = config('Database');
        $this->previousDefaultGroup = (string) ($databaseConfig->defaultGroup ?? 'default');
        $databaseConfig->defaultGroup = 'tests';
        helper('auth');
        Services::reset(true);
        $this->resetStreamFilterBuffer();
        $this->resetCanonicalTables();
    }

    protected function tearDown(): void
    {
        // The SQLite test connection is shared across test classes. Drop and
        // recreate this fixture's tables after each test so later legacy tests
        // that clean up only their own rows never observe our office matrix.
        $this->resetCanonicalTables();

        $databaseConfig = config('Database');
        $databaseConfig->defaultGroup = $this->previousDefaultGroup;
        Services::reset(true);
        parent::tearDown();
    }

    private function resetCanonicalTables(): void
    {
        CanonicalTestSchema::ensure($this->db);

        foreach ([
            'audit_log',
            'permission_role_sync_managed',
            'clergy_access_grant',
            'clergy_canonical_status',
            'clergy_ordination',
            'leadership_position',
            'deanery_parish_membership',
            'deanery',
            'auth_permissions_users',
            'auth_groups_users',
            'auth_identities',
            'profile',
            'user_person',
            'users',
            'person',
            'parish',
            'diocese',
            'province',
        ] as $table) {
            CanonicalTestSchema::reset($this->db, $table);
        }
    }

    public function testDryRunWritesNoGrantsShieldRowsManagedRowsOrAuditRows(): void
    {
        $this->seedFixtureMatrix();
        $baselineGrantCount = $this->db->table('clergy_access_grant')->countAllResults();

        $this->resetStreamFilterBuffer();
        command('clergy:provision-parish-clergy-grants');
        $summaries = $this->commandSummaries($this->getStreamFilterBuffer(), 'DRY-RUN');

        foreach (self::PERMISSIONS as $permission) {
            self::assertArrayHasKey($permission, $summaries);
            self::assertSame(6, $summaries[$permission]['inspected']);
            self::assertSame(4, $summaries[$permission]['eligible']);
            self::assertSame(3, $summaries[$permission]['would_provision']);
            self::assertSame(0, $summaries[$permission]['provisioned']);
            self::assertSame(0, $summaries[$permission]['skipped_existing']);
            self::assertSame(1, $summaries[$permission]['skipped_revoked']);
            self::assertSame(2, $summaries[$permission]['skipped_ineligible']);
        }

        self::assertSame($baselineGrantCount, $this->db->table('clergy_access_grant')->countAllResults());
        self::assertSame(0, $this->activeGrantCount());
        self::assertSame(0, $this->db->table('auth_permissions_users')->countAllResults());
        self::assertSame(0, $this->db->table('permission_role_sync_managed')->countAllResults());
        self::assertSame(0, $this->db->table('audit_log')->countAllResults());
    }

    public function testApplyProvisionsAllFivePermissionsWithOfficeProvenanceAndAudit(): void
    {
        $fixture = $this->seedFixtureMatrix();
        $operatorId = $this->insertRow('users', [
            'username' => 'backfill.operator.' . uniqid(),
            'active' => 1,
        ]);

        $this->resetStreamFilterBuffer();
        command('clergy:provision-parish-clergy-grants --apply --actor ' . $operatorId);
        $summaries = $this->commandSummaries($this->getStreamFilterBuffer(), 'APPLIED');

        foreach (self::PERMISSIONS as $permission) {
            self::assertArrayHasKey($permission, $summaries);
            self::assertSame(3, $summaries[$permission]['provisioned']);
            self::assertSame(1, $summaries[$permission]['skipped_revoked']);
        }

        foreach ($fixture['eligible'] as $officeKey => $office) {
            foreach (self::PERMISSIONS as $permission) {
                $grant = $this->db->table('clergy_access_grant')
                    ->where('source_position_id', $office['position_id'])
                    ->where('permission', $permission)
                    ->where('grant_type', 'office')
                    ->get()
                    ->getRowArray();

                self::assertNotNull($grant, $officeKey . ' must receive ' . $permission);
                self::assertSame($office['user_id'], (int) $grant['user_id']);
                self::assertSame('parish', (string) $grant['scope_type']);
                self::assertSame($office['parish_id'], (int) $grant['scope_id']);
                self::assertSame($fixture['reviewer_id'], (int) $grant['granted_by_user_id']);
                self::assertSame($office['expected_starts_at'], (string) $grant['starts_at']);
                self::assertSame($office['expected_ends_at'], $grant['ends_at'] === null ? null : (string) $grant['ends_at']);
                self::assertNull($grant['revoked_at']);

                $shield = $this->db->table('auth_permissions_users')
                    ->where('user_id', $office['user_id'])
                    ->where('permission', $permission)
                    ->get()
                    ->getResultArray();
                self::assertCount(1, $shield);

                $managed = $this->db->table('permission_role_sync_managed')
                    ->where('user_id', $office['user_id'])
                    ->where('permission', $permission)
                    ->where('source_type', 'office')
                    ->get()
                    ->getResultArray();
                self::assertCount(1, $managed);
                self::assertSame((string) $office['position_id'], (string) $managed[0]['source_key']);
                self::assertSame((int) $shield[0]['id'], (int) $managed[0]['permission_user_id']);
            }
        }

        self::assertSame(15, $this->activeGrantCount());
        self::assertSame(15, $this->db->table('auth_permissions_users')->countAllResults());
        self::assertSame(15, $this->db->table('permission_role_sync_managed')->countAllResults());

        $grantAudits = $this->db->table('audit_log')
            ->where('action', 'clergy.access_grant.backfill')
            ->get()
            ->getResultArray();
        self::assertCount(15, $grantAudits);

        $auditCountsByPermission = array_fill_keys(self::PERMISSIONS, 0);
        $eligibleUserIds = array_map(
            static fn (array $office): int => $office['user_id'],
            array_values($fixture['eligible'])
        );
        foreach ($grantAudits as $audit) {
            self::assertSame($operatorId, (int) $audit['user_id']);
            self::assertSame('clergy_access_grant', (string) $audit['entity_type']);
            $values = json_decode((string) $audit['new_values'], true);
            self::assertIsArray($values);
            self::assertContains($values['target_user_id'] ?? null, $eligibleUserIds);
            self::assertSame($fixture['reviewer_id'], $values['office_approved_by_id'] ?? null);
            self::assertSame('cli_backfill', $values['provisioning_source'] ?? null);
            self::assertArrayHasKey($values['permission'] ?? '', $auditCountsByPermission);
            $auditCountsByPermission[(string) $values['permission']]++;

            $committedGrant = $this->db->table('clergy_access_grant')
                ->where('id', (int) $audit['entity_id'])
                ->get()
                ->getRowArray();
            self::assertNotNull($committedGrant, 'Every post-commit audit row must reference a committed grant.');
        }
        foreach (self::PERMISSIONS as $permission) {
            self::assertSame(3, $auditCountsByPermission[$permission]);
        }

        foreach (self::PERMISSIONS as $permission) {
            $summaryAudit = $this->db->table('audit_log')
                ->where('action', $this->summaryAuditAction($permission))
                ->get()
                ->getRowArray();
            self::assertNotNull($summaryAudit, 'Missing summary audit for ' . $permission);
            self::assertSame($operatorId, (int) $summaryAudit['user_id']);
            $summaryValues = json_decode((string) $summaryAudit['new_values'], true);
            self::assertIsArray($summaryValues);
            self::assertSame($permission, $summaryValues['permission'] ?? null);
            self::assertSame('cli_backfill', $summaryValues['provisioning_source'] ?? null);
            self::assertSame(3, $summaryValues['provisioned'] ?? null);
            self::assertSame(1, $summaryValues['skipped_revoked'] ?? null);
        }
    }

    public function testExcludedOfficesAndRevokedHistoricalGrantsAreNeverProvisioned(): void
    {
        $fixture = $this->seedFixtureMatrix();

        command('clergy:provision-parish-clergy-grants --apply');

        foreach ($fixture['excluded_user_ids'] as $userId) {
            foreach (self::PERMISSIONS as $permission) {
                self::assertSame(0, $this->grantCount($permission, $userId, true));
                self::assertSame(0, $this->tablePermissionCount('auth_permissions_users', $permission, $userId));
                self::assertSame(0, $this->tablePermissionCount('permission_role_sync_managed', $permission, $userId));
            }
        }

        foreach (self::PERMISSIONS as $permission) {
            $rows = $this->db->table('clergy_access_grant')
                ->where('source_position_id', $fixture['revoked']['position_id'])
                ->where('permission', $permission)
                ->where('grant_type', 'office')
                ->get()
                ->getResultArray();
            self::assertCount(1, $rows, 'The revoked historical row must neither disappear nor be duplicated.');
            self::assertSame($fixture['revoked']['revoked_at'], (string) $rows[0]['revoked_at']);
            self::assertSame(0, $this->grantCount($permission, $fixture['revoked']['user_id'], true));
            self::assertSame(0, $this->tablePermissionCount('auth_permissions_users', $permission, $fixture['revoked']['user_id']));
            self::assertSame(0, $this->tablePermissionCount('permission_role_sync_managed', $permission, $fixture['revoked']['user_id']));
        }
    }

    public function testApplyIsIdempotentAndReconciliationFindsNoStaleSources(): void
    {
        $fixture = $this->seedFixtureMatrix();
        $operatorId = $this->insertRow('users', [
            'username' => 'backfill.operator.' . uniqid(),
            'active' => 1,
        ]);

        command('clergy:provision-parish-clergy-grants --apply --actor ' . $operatorId);
        $this->resetStreamFilterBuffer();
        command('clergy:provision-parish-clergy-grants --apply --actor ' . $operatorId);
        $secondRun = $this->commandSummaries($this->getStreamFilterBuffer(), 'APPLIED');

        foreach (self::PERMISSIONS as $permission) {
            self::assertArrayHasKey($permission, $secondRun);
            self::assertSame(0, $secondRun[$permission]['provisioned']);
            self::assertSame(3, $secondRun[$permission]['skipped_existing']);
            self::assertSame(1, $secondRun[$permission]['skipped_revoked']);
        }

        self::assertSame(15, $this->activeGrantCount());
        self::assertSame(15, $this->db->table('auth_permissions_users')->countAllResults());
        self::assertSame(15, $this->db->table('permission_role_sync_managed')->countAllResults());
        self::assertSame(15, $this->db->table('audit_log')
            ->where('action', 'clergy.access_grant.backfill')
            ->countAllResults());

        foreach ($fixture['eligible'] as $office) {
            foreach (self::PERMISSIONS as $permission) {
                self::assertSame(1, $this->grantCount($permission, $office['user_id'], true, $office['position_id']));
                self::assertSame(1, $this->tablePermissionCount('auth_permissions_users', $permission, $office['user_id']));
                self::assertSame(1, $this->tablePermissionCount('permission_role_sync_managed', $permission, $office['user_id']));
            }
        }

        $summaryCount = 0;
        foreach (self::PERMISSIONS as $permission) {
            $summaryCount += $this->db->table('audit_log')
                ->where('action', $this->summaryAuditAction($permission))
                ->countAllResults();
        }
        self::assertSame(5, $summaryCount, 'Idempotent reruns must not duplicate summary audit rows.');

        $reconcile = (new ClergyGrantReconciliationService($this->db))->reconcile(false);
        self::assertSame(15, $reconcile['inspected']);
        self::assertSame(0, $reconcile['stale_sources']);
        self::assertSame(0, $reconcile['removed_sources']);
        self::assertSame(0, $reconcile['removed_permissions']);
    }

    public function testFailureIsAtomicPerPermissionAndRerunCompletesMissingBatches(): void
    {
        $fixture = $this->seedFixtureMatrix();
        $operatorId = $this->insertRow('users', [
            'username' => 'backfill.operator.' . uniqid(),
            'active' => 1,
        ]);

        $grantTable = $this->db->protectIdentifiers('clergy_access_grant', true, false);
        $this->db->query(
            "CREATE TRIGGER trg_fail_parish_sacrament_backfill
             BEFORE INSERT ON {$grantTable}
             FOR EACH ROW
             WHEN NEW.permission = 'parish.sacrament.edit'
             BEGIN
                 SELECT RAISE(ABORT, 'simulated sacrament batch failure');
             END;"
        );

        try {
            $exit = $this->runProvisionCommand(['apply' => '', 'actor' => (string) $operatorId]);
            self::assertSame(EXIT_ERROR, $exit);

            self::assertSame(3, $this->grantCount('parish.register.edit', null, true));
            foreach (['parish.sacrament.edit', 'finance.report.view', 'budget.view', 'fund.view'] as $permission) {
                self::assertSame(0, $this->grantCount($permission, null, true));
                self::assertSame(0, $this->tablePermissionCount('auth_permissions_users', $permission));
                self::assertSame(0, $this->tablePermissionCount('permission_role_sync_managed', $permission));
            }

            $firstRunAudits = $this->db->table('audit_log')
                ->where('action', 'clergy.access_grant.backfill')
                ->get()
                ->getResultArray();
            self::assertCount(3, $firstRunAudits, 'Only the committed register batch may emit per-grant audit rows.');
            foreach ($firstRunAudits as $audit) {
                $values = json_decode((string) $audit['new_values'], true);
                self::assertSame('parish.register.edit', $values['permission'] ?? null);
                self::assertSame($operatorId, (int) $audit['user_id']);
            }
            self::assertSame(1, $this->db->table('audit_log')
                ->where('action', $this->summaryAuditAction('parish.register.edit'))
                ->countAllResults());
            foreach (['parish.sacrament.edit', 'finance.report.view', 'budget.view', 'fund.view'] as $permission) {
                self::assertSame(0, $this->db->table('audit_log')
                    ->where('action', $this->summaryAuditAction($permission))
                    ->countAllResults());
            }

            $this->db->query('DROP TRIGGER IF EXISTS trg_fail_parish_sacrament_backfill');

            $exit = $this->runProvisionCommand(['apply' => '', 'actor' => (string) $operatorId]);
            self::assertSame(EXIT_SUCCESS, $exit);

            foreach (self::PERMISSIONS as $permission) {
                self::assertSame(3, $this->grantCount($permission, null, true));
                self::assertSame(3, $this->tablePermissionCount('auth_permissions_users', $permission));
                self::assertSame(3, $this->tablePermissionCount('permission_role_sync_managed', $permission));
            }
            self::assertSame(15, $this->activeGrantCount());
            self::assertSame(15, $this->db->table('auth_permissions_users')->countAllResults());
            self::assertSame(15, $this->db->table('permission_role_sync_managed')->countAllResults());
            self::assertSame(15, $this->db->table('audit_log')
                ->where('action', 'clergy.access_grant.backfill')
                ->countAllResults());

            foreach ($fixture['eligible'] as $office) {
                self::assertSame(
                    1,
                    $this->grantCount('parish.register.edit', $office['user_id'], true, $office['position_id']),
                    'The rerun must skip rather than duplicate the already-committed register grant.'
                );
            }
        } finally {
            $this->db->query('DROP TRIGGER IF EXISTS trg_fail_parish_sacrament_backfill');
        }
    }

    /**
     * Seed the complete eligibility matrix used by every test.
     *
     * @return array{
     *     diocese_id:int,
     *     parish_id:int,
     *     cathedral_id:int,
     *     mission_id:int,
     *     reviewer_id:int,
     *     eligible:array<string,array{user_id:int,position_id:int,parish_id:int,expected_starts_at:string,expected_ends_at:?string}>,
     *     excluded_user_ids:list<int>,
     *     revoked:array{user_id:int,position_id:int,revoked_at:string}
     * }
     */
    private function seedFixtureMatrix(): array
    {
        $provinceId = $this->insertRow('province', [
            'name' => 'Backfill Province',
            'province_number' => 'PB',
        ]);
        $dioceseId = $this->insertRow('diocese', [
            'province_id' => $provinceId,
            'name' => 'Backfill Diocese',
        ]);
        $parishId = $this->insertRow('parish', [
            'diocese_id' => $dioceseId,
            'name' => 'Backfill Parish',
            'congregation_type' => 'parish',
        ]);
        $cathedralId = $this->insertRow('parish', [
            'diocese_id' => $dioceseId,
            'name' => 'Backfill Cathedral',
            'congregation_type' => 'cathedral',
        ]);
        $missionId = $this->insertRow('parish', [
            'diocese_id' => $dioceseId,
            'name' => 'Backfill Mission',
            'congregation_type' => 'mission',
        ]);
        $reviewerId = $this->insertRow('users', [
            'username' => 'ordinary.reviewer.' . uniqid(),
            'active' => 1,
        ]);

        $rectorStart = date('Y-m-d', strtotime('-18 months'));
        $rectorEnd = date('Y-m-d', strtotime('+18 months'));
        $vicarStart = date('Y-m-d', strtotime('-12 months'));
        $deanStart = date('Y-m-d', strtotime('-9 months'));
        $revokedVicarStart = date('Y-m-d', strtotime('-8 months'));

        [$rectorUser, $rectorPosition] = $this->createApprovedParishCleric(
            $dioceseId,
            $parishId,
            'rector',
            1,
            'resident',
            true,
            $rectorStart,
            $rectorEnd,
            $reviewerId
        );
        [$vicarUser, $vicarPosition] = $this->createApprovedParishCleric(
            $dioceseId,
            $missionId,
            'vicar',
            1,
            'resident',
            true,
            $vicarStart,
            null,
            $reviewerId
        );
        [$deanInChargeUser, $deanInChargePosition] = $this->createApprovedParishCleric(
            $dioceseId,
            $cathedralId,
            'cathedral_dean',
            1,
            'resident',
            true,
            $deanStart,
            null,
            $reviewerId
        );
        [$deanNoChargeUser] = $this->createApprovedParishCleric(
            $dioceseId,
            $cathedralId,
            'cathedral_dean',
            0,
            'resident',
            true,
            $deanStart,
            null,
            $reviewerId
        );
        [$suspendedUser] = $this->createApprovedParishCleric(
            $dioceseId,
            $parishId,
            'priest_in_charge',
            1,
            'suspended',
            true,
            $vicarStart,
            null,
            $reviewerId
        );
        [$revokedVicarUser, $revokedVicarPosition] = $this->createApprovedParishCleric(
            $dioceseId,
            $missionId,
            'vicar',
            1,
            'resident',
            true,
            $revokedVicarStart,
            null,
            $reviewerId
        );

        $revokedAt = date('Y-m-d H:i:s', strtotime('-1 month'));
        foreach (self::PERMISSIONS as $permission) {
            $this->insertRow('clergy_access_grant', [
                'user_id' => $revokedVicarUser,
                'permission' => $permission,
                'scope_type' => 'parish',
                'scope_id' => $missionId,
                'source_position_id' => $revokedVicarPosition,
                'grant_type' => 'office',
                'granted_by_user_id' => $reviewerId,
                'starts_at' => $revokedVicarStart . ' 00:00:00',
                'revoked_at' => $revokedAt,
                'created_at' => date('Y-m-d H:i:s', strtotime('-2 months')),
            ]);
        }

        $deaneryId = $this->insertRow('deanery', [
            'diocese_id' => $dioceseId,
            'code' => 'BACKFILL',
            'name' => 'Backfill Deanery',
            'active' => 1,
        ]);
        [$regionalDeanUser, $regionalDeanPerson] = $this->createClergyUser($dioceseId);
        $this->insertRow('leadership_position', [
            'user_id' => $regionalDeanUser,
            'person_id' => $regionalDeanPerson,
            'scope_type' => 'deanery',
            'deanery_id' => $deaneryId,
            'diocese_id' => $dioceseId,
            'role_code' => 'regional_dean',
            'title' => 'Regional Dean',
            'role_category' => 'clergy',
            'clergy_order' => 'priest',
            'active' => 1,
            'started_at' => $vicarStart,
            'approved_by_user_id' => $reviewerId,
            'approved_at' => date('Y-m-d H:i:s'),
            'approval_evidence_reference' => 'ev-regional-' . uniqid(),
        ]);

        [$curateUser, $curatePerson] = $this->createClergyUser($dioceseId);
        $this->insertRow('leadership_position', [
            'user_id' => $curateUser,
            'person_id' => $curatePerson,
            'scope_type' => 'parish',
            'parish_id' => $parishId,
            'role_code' => 'curate',
            'title' => 'Curate',
            'role_category' => 'clergy',
            'clergy_order' => 'priest',
            'active' => 1,
            'started_at' => $vicarStart,
            'approved_by_user_id' => $reviewerId,
            'approved_at' => date('Y-m-d H:i:s'),
            'approval_evidence_reference' => 'ev-curate-' . uniqid(),
        ]);

        return [
            'diocese_id' => $dioceseId,
            'parish_id' => $parishId,
            'cathedral_id' => $cathedralId,
            'mission_id' => $missionId,
            'reviewer_id' => $reviewerId,
            'eligible' => [
                'rector' => [
                    'user_id' => $rectorUser,
                    'position_id' => $rectorPosition,
                    'parish_id' => $parishId,
                    'expected_starts_at' => $rectorStart . ' 00:00:00',
                    'expected_ends_at' => $rectorEnd . ' 23:59:59',
                ],
                'vicar' => [
                    'user_id' => $vicarUser,
                    'position_id' => $vicarPosition,
                    'parish_id' => $missionId,
                    'expected_starts_at' => $vicarStart . ' 00:00:00',
                    'expected_ends_at' => null,
                ],
                'cathedral_dean' => [
                    'user_id' => $deanInChargeUser,
                    'position_id' => $deanInChargePosition,
                    'parish_id' => $cathedralId,
                    'expected_starts_at' => $deanStart . ' 00:00:00',
                    'expected_ends_at' => null,
                ],
            ],
            'excluded_user_ids' => [
                $deanNoChargeUser,
                $suspendedUser,
                $regionalDeanUser,
                $curateUser,
            ],
            'revoked' => [
                'user_id' => $revokedVicarUser,
                'position_id' => $revokedVicarPosition,
                'revoked_at' => $revokedAt,
            ],
        ];
    }

    /** @return array{0:int,1:int} */
    private function createClergyUser(
        int $dioceseId,
        string $standingCode = 'resident',
        bool $portalEnabled = true,
        string $orderCode = 'priest'
    ): array {
        $suffix = substr(uniqid(), -8);
        $personId = $this->insertRow('person', [
            'first_name' => 'Backfill',
            'last_name' => 'Cleric ' . $suffix,
        ]);
        $userId = $this->insertRow('users', [
            'username' => 'backfill.cleric.' . $suffix,
            'active' => 1,
        ]);
        $this->insertRow('auth_identities', [
            'user_id' => $userId,
            'type' => 'email_password',
            'secret' => 'backfill.cleric.' . $suffix . '@example.test',
        ]);
        $this->insertRow('user_person', [
            'user_id' => $userId,
            'person_id' => $personId,
            'is_primary' => 1,
        ]);
        $this->insertRow('profile', [
            'user_id' => $userId,
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'first_name' => 'Backfill',
            'last_name' => 'Cleric ' . $suffix,
            'portal_access' => $portalEnabled ? 'enabled' : 'invited',
        ]);
        $this->insertRow('clergy_ordination', [
            'person_id' => $personId,
            'order_code' => $orderCode,
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $this->insertRow('clergy_canonical_status', [
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'status_code' => $standingCode,
            'effective_from' => date('Y-m-d', strtotime('-24 months')),
        ]);

        return [$userId, $personId];
    }

    /** @return array{0:int,1:int} */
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
            'user_id' => $userId,
            'person_id' => $personId,
            'scope_type' => 'parish',
            'parish_id' => $parishId,
            'role_code' => $roleCode,
            'title' => ucwords(str_replace('_', ' ', $roleCode)),
            'role_category' => 'clergy',
            'clergy_order' => 'priest',
            'pastoral_in_charge' => $pastoralInCharge,
            'active' => 1,
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'approved_by_user_id' => $reviewerId,
            'approved_at' => date('Y-m-d H:i:s'),
            'approval_evidence_reference' => 'ev-' . $roleCode . '-' . uniqid(),
        ]);

        return [$userId, $positionId];
    }

    /**
     * Parse the command's one-line JSON summaries.
     *
     * @return array<string,array<string,int>>
     */
    private function commandSummaries(string $output, string $mode): array
    {
        $summaries = [];
        foreach (self::PERMISSIONS as $permission) {
            $pattern = '/' . preg_quote($mode . ' ' . $permission . ': ', '/') . '(\{[^\r\n]+\})/';
            if (preg_match($pattern, $output, $matches) !== 1) {
                continue;
            }
            $decoded = json_decode($matches[1], true);
            if (is_array($decoded)) {
                $summaries[$permission] = $decoded;
            }
        }

        return $summaries;
    }

    private function summaryAuditAction(string $permission): string
    {
        return 'clergy.' . str_replace('.', '_', $permission) . '.backfill';
    }

    private function activeGrantCount(): int
    {
        return $this->db->table('clergy_access_grant')
            ->whereIn('permission', self::PERMISSIONS)
            ->where('revoked_at', null)
            ->countAllResults();
    }

    private function grantCount(string $permission, ?int $userId = null, bool $activeOnly = false, ?int $positionId = null): int
    {
        $builder = $this->db->table('clergy_access_grant')
            ->where('permission', $permission);
        if ($userId !== null) {
            $builder->where('user_id', $userId);
        }
        if ($activeOnly) {
            $builder->where('revoked_at', null);
        }
        if ($positionId !== null) {
            $builder->where('source_position_id', $positionId);
        }

        return $builder->countAllResults();
    }

    private function tablePermissionCount(string $table, string $permission, ?int $userId = null): int
    {
        $builder = $this->db->table($table)->where('permission', $permission);
        if ($userId !== null) {
            $builder->where('user_id', $userId);
        }

        return $builder->countAllResults();
    }

    /** @param array<array-key,string|null> $params */
    private function runProvisionCommand(array $params): int
    {
        CLI::init();
        $reflection = new \ReflectionProperty(CLI::class, 'options');
        $previousOptions = $reflection->getValue();
        $reflection->setValue(null, []);

        $command = new ProvisionParishClergyGrants(service('logger'), service('commands'));
        ob_start();
        try {
            return $command->run($params);
        } finally {
            ob_end_clean();
            $reflection->setValue(null, $previousOptions);
        }
    }

    /** @param array<string,mixed> $data */
    private function insertRow(string $table, array $data): int
    {
        $this->db->table($table)->insert($data);

        return (int) $this->db->insertID();
    }
}
