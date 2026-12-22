<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Services\ClergyAuthorizationService;
use App\Services\ClergyReviewService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

/**
 * MySQL-only regression coverage for concurrent Shield permission provisioning
 * and office revocation under InnoDB REPEATABLE READ. SQLite cannot exercise
 * cross-connection snapshots or FOR UPDATE row locks.
 *
 * @internal
 */
final class RegistrationModerationBackfillConcurrencyMySqlTest extends CIUnitTestCase
{
    private ?BaseConnection $connA = null;
    private ?BaseConnection $connB = null;
    private string $previousDefaultGroup = 'default';

    /** @var array<string, list<int>> */
    private array $fixtureIds = [
        'users' => [],
        'person' => [],
        'parish' => [],
        'diocese' => [],
        'province' => [],
        'leadership_position' => [],
        'clergy_access_grant' => [],
        'clergy_ordination' => [],
        'clergy_canonical_status' => [],
        'profile' => [],
        'user_person' => [],
        'auth_identities' => [],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $databaseConfig = config('Database');
        $this->previousDefaultGroup = (string) ($databaseConfig->defaultGroup ?? 'default');
        $databaseConfig->defaultGroup = 'tests';
        \CodeIgniter\Config\Factories::reset('models');
    }

    protected function tearDown(): void
    {
        config('Database')->defaultGroup = $this->previousDefaultGroup;

        foreach (['connA', 'connB'] as $property) {
            if ($this->{$property} instanceof BaseConnection) {
                try {
                    $this->{$property}->query('ROLLBACK');
                } catch (\Throwable) {
                    // No transaction may be active.
                }
                $this->{$property}->close();
                $this->{$property} = null;
            }
        }

        try {
            $db = db_connect('tests');
            if ($db->DBDriver === 'MySQLi') {
                if ($this->fixtureIds['users'] !== []) {
                    $db->table('permission_role_sync_managed')->whereIn('user_id', $this->fixtureIds['users'])->delete();
                    $db->table('auth_permissions_users')->whereIn('user_id', $this->fixtureIds['users'])->delete();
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
                    if ($this->fixtureIds[$table] !== []) {
                        $db->table($table)->whereIn('id', $this->fixtureIds[$table])->delete();
                    }
                }
            }
        } catch (\Throwable) {
            // Cleanup is best-effort; assertions already reported any failure.
        }

        parent::tearDown();
    }

    public function testRevocationBetweenBackfillItemsDoesNotLeaveUnusableModerationGrant(): void
    {
        [$connA, $connB] = $this->connections();
        [$dioceseId, $parishA, $parishB, $missionB, $ordinaryUser, $priestA, $posA, $priestB, $rectorBPos, $vicarBPos, $oldPermId] = $this->seedDualOfficeFixture($connA);

        $connA->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->assertTrue($connA->transBegin());

        $now = date('Y-m-d H:i:s');
        $reviewA = new ClergyReviewService($connA);
        // First office write establishes $connA's pre-revocation REPEATABLE READ snapshot.
        $reviewA->provisionOfficePermission(
            $priestA,
            $posA,
            'registration.moderate',
            'parish',
            $parishA,
            $ordinaryUser,
            '2026-01-01 00:00:00',
            null,
            $now
        );
        // Establish $connA's REPEATABLE READ consistent-read snapshot before revocation.
        $preRevokeSnapshot = $connA->table('auth_permissions_users')
            ->select('id')
            ->where('user_id', $priestB)
            ->where('permission', 'registration.moderate')
            ->get()
            ->getRowArray();
        $this->assertNotNull($preRevokeSnapshot);
        $this->assertSame($oldPermId, (int) $preRevokeSnapshot['id']);

        // Concurrent diocesan reviewer revokes Priest B's rectorship (the sole existing source
        // of their Shield `registration.moderate` permission) on a separate connection.
        $authB = $this->dbBackedAuth($connB);
        $this->assertTrue($authB->allows($ordinaryUser, 'clergy.appointment.manage', 'diocese', $dioceseId), 'Ordinary bishop must be authorized for clergy.appointment.manage');
        $reviewB = new ClergyReviewService($connB, $authB);
        $this->assertTrue($reviewB->revokeOffice($rectorBPos, $ordinaryUser));
        $this->assertSame(0, $connB->table('auth_permissions_users')
            ->where('id', $oldPermId)
            ->countAllResults());

        // Confirm $connA's non-locking snapshot still sees the deleted Shield row before backfill runs.
        $staleSnapshotRow = $connA->table('auth_permissions_users')
            ->select('id')
            ->where('user_id', $priestB)
            ->where('permission', 'registration.moderate')
            ->get()
            ->getRowArray();
        $this->assertNotNull($staleSnapshotRow);
        $this->assertSame($oldPermId, (int) $staleSnapshotRow['id']);

        // Backfill on $connA now reaches Priest B's surviving vicarage and must use current reads
        // under the user lock, recreating a live auth_permissions_users row rather than reusing $oldPermId.
        $summary = $reviewA->backfillRegistrationModerate(true);
        $this->assertSame(1, $summary['provisioned']);
        $this->assertTrue($connA->transCommit());

        $connC = Database::connect('tests', false);
        try {
            $livePerm = $connC->table('auth_permissions_users')
                ->where('user_id', $priestB)
                ->where('permission', 'registration.moderate')
                ->get()
                ->getRowArray();
            $this->assertNotNull($livePerm);
            $this->assertNotSame($oldPermId, (int) $livePerm['id']);

            $vicarProvenance = $connC->table('permission_role_sync_managed')
                ->where('user_id', $priestB)
                ->where('permission', 'registration.moderate')
                ->where('source_type', 'office')
                ->where('source_key', (string) $vicarBPos)
                ->get()
                ->getRowArray();
            $this->assertNotNull($vicarProvenance);
            $this->assertSame((int) $livePerm['id'], (int) $vicarProvenance['permission_user_id']);

            $authC = $this->dbBackedAuth($connC);
            $this->assertTrue($authC->allows($priestB, 'registration.moderate', 'parish', $missionB));
            $this->assertFalse($authC->allows($priestB, 'registration.moderate', 'parish', $parishB));
        } finally {
            $connC->close();
        }
    }

    public function testInFlightBackfillSerializesConcurrentRevocationAndPreservesShieldPermission(): void
    {
        [$connA, $connB] = $this->connections();
        [, , , $missionB, , , , $priestB, $rectorBPos, $vicarBPos, $permId] = $this->seedDualOfficeFixture($connA, false);

        // Hold an in-flight backfill open on $connA so $priestB's user lock and uncommitted
        // vicarage provenance row are held while $connB attempts a concurrent revocation.
        $connA->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->assertTrue($connA->transBegin());
        $reviewA = new ClergyReviewService($connA);
        $summary = $reviewA->backfillRegistrationModerate(true);
        $this->assertSame(1, $summary['provisioned']);

        $connB->query('SET SESSION innodb_lock_wait_timeout = 1');
        $this->assertTrue($connB->transBegin());
        $timedOut = false;
        try {
            (new ClergyReviewService($connB))->endOfficeForCanonicalTransfer($rectorBPos, date('Y-m-d'));
        } catch (\Throwable $e) {
            $timedOut = true;
            $this->assertMatchesRegularExpression('/Lock wait timeout exceeded|Deadlock/i', $e->getMessage());
        }
        $this->assertTrue($timedOut, 'Concurrent revocation must block on the user lock held by in-flight backfill.');
        $connB->transRollback();
        $connB->resetTransStatus();

        $this->assertTrue($connA->transCommit());

        // Once backfill commits, revocation proceeds and preserves $permId because the vicarage source remains.
        $this->assertTrue($connB->transBegin());
        $this->assertTrue((new ClergyReviewService($connB))->endOfficeForCanonicalTransfer($rectorBPos, date('Y-m-d')));
        $this->assertTrue($connB->transCommit());

        $connC = Database::connect('tests', false);
        try {
            $this->assertSame(0, $connC->table('permission_role_sync_managed')
                ->where('source_type', 'office')
                ->where('source_key', (string) $rectorBPos)
                ->countAllResults());
            $this->assertSame(1, $connC->table('permission_role_sync_managed')
                ->where('source_type', 'office')
                ->where('source_key', (string) $vicarBPos)
                ->countAllResults());
            $this->assertSame(1, $connC->table('auth_permissions_users')
                ->where('id', $permId)
                ->where('user_id', $priestB)
                ->where('permission', 'registration.moderate')
                ->countAllResults());

            $authC = $this->dbBackedAuth($connC);
            $this->assertTrue($authC->allows($priestB, 'registration.moderate', 'parish', $missionB));
        } finally {
            $connC->close();
        }
    }

    /**
     * @return array{0: BaseConnection, 1: BaseConnection}
     */
    private function connections(): array
    {
        if (! $this->connA instanceof BaseConnection) {
            $this->connA = Database::connect('tests', false);
            $this->connB = Database::connect('tests', false);
        }

        $requiredTables = [
            'users', 'person', 'parish', 'diocese', 'province',
            'leadership_position', 'clergy_ordination', 'clergy_canonical_status',
            'clergy_access_grant', 'auth_permissions_users', 'permission_role_sync_managed',
        ];
        if ($this->connA->DBDriver !== 'MySQLi') {
            $this->markTestSkipped('Registration moderation backfill concurrency test requires the migrated MySQL fixture.');
        }
        foreach ($requiredTables as $table) {
            if (! $this->connA->tableExists($table)) {
                $this->markTestSkipped('Registration moderation backfill concurrency test requires table: ' . $table);
            }
        }

        return [$this->connA, $this->connB];
    }

    private function dbBackedAuth(BaseConnection $db): ClergyAuthorizationService
    {
        return new ClergyAuthorizationService(
            $db,
            static fn (int $uid, string $permission): bool => $db->table('auth_permissions_users')
                ->where('user_id', $uid)
                ->where('permission', $permission)
                ->countAllResults() > 0
        );
    }

    /**
     * @return array{0:int,1:int,2:int,3:int,4:int,5:int,6:int,7:int,8:int,9:int,10:int}
     */
    private function seedDualOfficeFixture(BaseConnection $db, bool $includePriestA = true): array
    {
        $token = substr(bin2hex(random_bytes(4)), 0, 7);
        $now = date('Y-m-d H:i:s');

        $provinceId = $this->insert($db, 'province', [
            'name' => 'Prov Conc ' . $token,
            'province_number' => strtoupper(substr($token, 0, 4)),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $dioceseId = $this->insert($db, 'diocese', [
            'province_id' => $provinceId,
            'name' => 'Diocese Conc ' . $token,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $parishA = $this->insert($db, 'parish', [
            'diocese_id' => $dioceseId,
            'name' => 'Parish A ' . $token,
            'congregation_type' => 'parish',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $parishB = $this->insert($db, 'parish', [
            'diocese_id' => $dioceseId,
            'name' => 'Parish B ' . $token,
            'congregation_type' => 'parish',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $missionB = $this->insert($db, 'parish', [
            'diocese_id' => $dioceseId,
            'name' => 'Mission B ' . $token,
            'congregation_type' => 'mission',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $approverUser = $this->insert($db, 'users', [
            'username' => 'sys_' . $token,
            'active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Diocesan bishop reviewer authorized for revokeOffice()
        $ordinaryPerson = $this->insert($db, 'person', [
            'first_name' => 'Bishop',
            'last_name' => 'Conc ' . $token,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $ordinaryUser = $this->insert($db, 'users', [
            'username' => 'bp_' . $token,
            'active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insert($db, 'auth_identities', [
            'user_id' => $ordinaryUser,
            'type' => 'email_password',
            'secret' => 'bp_' . $token . '@example.org',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insert($db, 'user_person', [
            'user_id' => $ordinaryUser,
            'person_id' => $ordinaryPerson,
            'is_primary' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insert($db, 'profile', [
            'user_id' => $ordinaryUser,
            'person_id' => $ordinaryPerson,
            'diocese_id' => $dioceseId,
            'portal_access' => 'enabled',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insert($db, 'clergy_ordination', [
            'person_id' => $ordinaryPerson,
            'order_code' => 'bishop',
            'verification_status' => 'verified',
            'verified_by_user_id' => $approverUser,
            'verified_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insert($db, 'clergy_canonical_status', [
            'person_id' => $ordinaryPerson,
            'diocese_id' => $dioceseId,
            'status_code' => 'resident',
            'effective_from' => date('Y-m-d', strtotime('-1 month')),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $bishopPos = $this->insert($db, 'leadership_position', [
            'user_id' => $ordinaryUser,
            'person_id' => $ordinaryPerson,
            'scope_type' => 'diocese',
            'diocese_id' => $dioceseId,
            'role_code' => 'diocesan_bishop',
            'title' => 'Diocesan Bishop',
            'role_category' => 'clergy',
            'active' => 1,
            'started_at' => '2026-01-01',
            'approved_by_user_id' => $approverUser,
            'approved_at' => $now,
            'approval_evidence_reference' => 'ev-bp-' . $token,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insert($db, 'clergy_access_grant', [
            'user_id' => $ordinaryUser,
            'permission' => 'clergy.appointment.manage',
            'scope_type' => 'diocese',
            'scope_id' => $dioceseId,
            'source_position_id' => $bishopPos,
            'grant_type' => 'office',
            'granted_by_user_id' => $approverUser,
            'starts_at' => '2026-01-01 00:00:00',
            'created_at' => $now,
        ]);
        $db->table('auth_permissions_users')->insert([
            'user_id' => $ordinaryUser,
            'permission' => 'clergy.appointment.manage',
            'created_at' => $now,
        ]);

        // Priest A (optional first backfill item, already provisioned if $includePriestA is false)
        [$priestA, $priestAPerson] = $this->seedPriest($db, $dioceseId, $ordinaryUser, 'pa_' . $token, $now);
        $posA = $this->insert($db, 'leadership_position', [
            'user_id' => $priestA,
            'person_id' => $priestAPerson,
            'scope_type' => 'parish',
            'parish_id' => $parishA,
            'role_code' => 'rector',
            'title' => 'Rector',
            'role_category' => 'clergy',
            'pastoral_in_charge' => 1,
            'active' => 1,
            'started_at' => '2026-01-01',
            'approved_by_user_id' => $ordinaryUser,
            'approved_at' => $now,
            'approval_evidence_reference' => 'ev-pa-' . $token,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if (! $includePriestA) {
            $this->insert($db, 'clergy_access_grant', [
                'user_id' => $priestA,
                'permission' => 'registration.moderate',
                'scope_type' => 'parish',
                'scope_id' => $parishA,
                'source_position_id' => $posA,
                'grant_type' => 'office',
                'granted_by_user_id' => $ordinaryUser,
                'starts_at' => '2026-01-01 00:00:00',
                'created_at' => $now,
            ]);
        }

        // Priest B: holds BOTH rectorship at parishB (with existing registration.moderate + Shield row)
        // and vicarage at missionB (eligible for backfill).
        [$priestB, $priestBPerson] = $this->seedPriest($db, $dioceseId, $ordinaryUser, 'pb_' . $token, $now);
        $rectorBPos = $this->insert($db, 'leadership_position', [
            'user_id' => $priestB,
            'person_id' => $priestBPerson,
            'scope_type' => 'parish',
            'parish_id' => $parishB,
            'role_code' => 'rector',
            'title' => 'Rector',
            'role_category' => 'clergy',
            'pastoral_in_charge' => 1,
            'active' => 1,
            'started_at' => '2026-01-01',
            'approved_by_user_id' => $ordinaryUser,
            'approved_at' => $now,
            'approval_evidence_reference' => 'ev-pb1-' . $token,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insert($db, 'clergy_access_grant', [
            'user_id' => $priestB,
            'permission' => 'registration.moderate',
            'scope_type' => 'parish',
            'scope_id' => $parishB,
            'source_position_id' => $rectorBPos,
            'grant_type' => 'office',
            'granted_by_user_id' => $ordinaryUser,
            'starts_at' => '2026-01-01 00:00:00',
            'created_at' => $now,
        ]);
        $db->table('auth_permissions_users')->insert([
            'user_id' => $priestB,
            'permission' => 'registration.moderate',
            'created_at' => $now,
        ]);
        $oldPermId = (int) $db->insertID();
        $db->table('permission_role_sync_managed')->insert([
            'user_id' => $priestB,
            'permission' => 'registration.moderate',
            'permission_user_id' => $oldPermId,
            'source_type' => 'office',
            'source_key' => (string) $rectorBPos,
            'created_at' => $now,
        ]);

        $vicarBPos = $this->insert($db, 'leadership_position', [
            'user_id' => $priestB,
            'person_id' => $priestBPerson,
            'scope_type' => 'parish',
            'parish_id' => $missionB,
            'role_code' => 'vicar',
            'title' => 'Vicar',
            'role_category' => 'clergy',
            'pastoral_in_charge' => 1,
            'active' => 1,
            'started_at' => '2026-02-01',
            'approved_by_user_id' => $ordinaryUser,
            'approved_at' => $now,
            'approval_evidence_reference' => 'ev-pb2-' . $token,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [$dioceseId, $parishA, $parishB, $missionB, $ordinaryUser, $priestA, $posA, $priestB, $rectorBPos, $vicarBPos, $oldPermId];
    }

    /**
     * @return array{0:int,1:int}
     */
    private function seedPriest(BaseConnection $db, int $dioceseId, int $verifierId, string $slug, string $now): array
    {
        $personId = $this->insert($db, 'person', [
            'first_name' => 'Priest',
            'last_name' => $slug,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $userId = $this->insert($db, 'users', [
            'username' => substr($slug, 0, 30),
            'active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insert($db, 'auth_identities', [
            'user_id' => $userId,
            'type' => 'email_password',
            'secret' => $slug . '@example.org',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insert($db, 'user_person', [
            'user_id' => $userId,
            'person_id' => $personId,
            'is_primary' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insert($db, 'profile', [
            'user_id' => $userId,
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'portal_access' => 'enabled',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insert($db, 'clergy_ordination', [
            'person_id' => $personId,
            'order_code' => 'priest',
            'verification_status' => 'verified',
            'verified_by_user_id' => $verifierId,
            'verified_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insert($db, 'clergy_canonical_status', [
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'status_code' => 'resident',
            'effective_from' => date('Y-m-d', strtotime('-1 month')),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [$userId, $personId];
    }

    private function insert(BaseConnection $db, string $table, array $data): int
    {
        $db->table($table)->insert($data);
        $id = (int) $db->insertID();
        $this->fixtureIds[$table][] = $id;
        return $id;
    }
}
