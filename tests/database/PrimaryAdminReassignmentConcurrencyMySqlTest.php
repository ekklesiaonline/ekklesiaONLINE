<?php

use App\Models\DioceseAdminPrimaryModel;
use App\Models\ProvinceAdminPrimaryModel;
use App\Services\SystemAdminUserService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

/**
 * MySQL-only regression coverage for serialized primary transfers and
 * reassignment reconciliation. SQLite cannot exercise InnoDB row locks.
 *
 * @internal
 */
final class PrimaryAdminReassignmentConcurrencyMySqlTest extends CIUnitTestCase
{
    private const PROVINCE_PRIMARY_PERMISSIONS = [
        'province.primary',
        'province.admin.create',
        'province.admin.update',
        'province.admin.delete',
        'province.admin.reset_password',
    ];

    private const DIOCESE_PRIMARY_PERMISSIONS = [
        'diocese.primary',
        'diocese.admin.create',
        'diocese.admin.update',
        'diocese.admin.delete',
        'diocese.admin.reset_password',
    ];

    private ?BaseConnection $connA = null;
    private ?BaseConnection $connB = null;

    /** @var array{users: list<int>, provinces: list<int>, dioceses: list<int>} */
    private array $fixtureIds = ['users' => [], 'provinces' => [], 'dioceses' => []];

    protected function tearDown(): void
    {
        foreach (['connA', 'connB'] as $property) {
            if ($this->{$property} instanceof BaseConnection) {
                try {
                    $this->{$property}->query('ROLLBACK');
                } catch (\Throwable $e) {
                    // No transaction may be active.
                }
                $this->{$property}->close();
                $this->{$property} = null;
            }
        }

        try {
            $db = db_connect('tests');
            if ($db->DBDriver === 'MySQLi') {
                foreach ($this->fixtureIds['users'] as $userId) {
                    $db->table('auth_permissions_users')->where('user_id', $userId)->delete();
                    $db->table('province_admin_primary')->where('user_id', $userId)->delete();
                    $db->table('diocese_admin_primary')->where('user_id', $userId)->delete();
                }
                foreach ($this->fixtureIds['users'] as $userId) {
                    $db->table('users')->where('id', $userId)->delete();
                }
                foreach ($this->fixtureIds['dioceses'] as $dioceseId) {
                    $db->table('diocese_admin_primary')->where('diocese_id', $dioceseId)->delete();
                    $db->table('diocese')->where('id', $dioceseId)->delete();
                }
                foreach ($this->fixtureIds['provinces'] as $provinceId) {
                    $db->table('province_admin_primary')->where('province_id', $provinceId)->delete();
                    $db->table('province')->where('id', $provinceId)->delete();
                }
            }
        } catch (\Throwable $e) {
            // Cleanup is best-effort; assertions already reported the failure.
        }

        parent::tearDown();
    }

    public function testCommittedTransferIsNotErasedByLaterReassignment(): void
    {
        [$connA, $connB] = $this->connections();
        [$provinceOneId, $provinceTwoId, $oldUserId, $replacementUserId] = $this->seedFixture($connA);

        $transferModel = new ProvinceAdminPrimaryModel($connB);
        $this->assertTrue($transferModel->setPrimary($provinceOneId, $replacementUserId, null));

        $this->assertPrimaryPermissionsTransferred($connA, self::PROVINCE_PRIMARY_PERMISSIONS, $oldUserId, $replacementUserId);

        $connA->transStart();
        $cleared = (new SystemAdminUserService($connA))
            ->reconcileScopePrimaryAssignments($oldUserId, 'provinceadmin', $provinceTwoId, 0);
        $connA->transComplete();

        $this->assertTrue($connA->transStatus());
        $this->assertSame(['province' => [], 'diocese' => []], $cleared);
        $this->assertSame(
            $replacementUserId,
            (int) ($connA->table('province_admin_primary')->where('province_id', $provinceOneId)->get()->getRowArray()['user_id'] ?? 0)
        );
    }

    public function testLockedReassignmentBlocksConcurrentTransferUntilCommit(): void
    {
        [$connA, $connB] = $this->connections();
        [$provinceOneId, $provinceTwoId, $oldUserId, $replacementUserId] = $this->seedFixture($connA);

        $connA->transStart();
        $cleared = (new SystemAdminUserService($connA))
            ->reconcileScopePrimaryAssignments($oldUserId, 'provinceadmin', $provinceTwoId, 0);

        $this->assertSame([$provinceOneId], $cleared['province']);

        $connB->query('SET SESSION innodb_lock_wait_timeout = 1');
        $blockedModel = new ProvinceAdminPrimaryModel($connB);
        $this->assertFalse(
            $blockedModel->setPrimary($provinceOneId, $replacementUserId, null),
            'Concurrent transfer should block on the reconciliation row lock and fail while that transaction is open'
        );
        $this->assertFailedOnLockingPrimaryRowRead(
            $connB,
            'province_admin_primary',
            'province_id',
            $provinceOneId,
            'Concurrent province transfer'
        );

        $connA->transComplete();
        $this->assertTrue($connA->transStatus());

        // A lock-wait timeout can leave the victim connection's transaction in
        // a server-dependent state. Use a fresh connection for the post-commit
        // ordering assertion, mirroring a later request/connection in production.
        $connC = Database::connect('tests', false);
        try {
            $retryModel = new ProvinceAdminPrimaryModel($connC);
            $this->assertTrue($retryModel->setPrimary($provinceOneId, $replacementUserId, null));
        } finally {
            $connC->close();
        }

        $this->assertSame(
            $replacementUserId,
            (int) ($connA->table('province_admin_primary')->where('province_id', $provinceOneId)->get()->getRowArray()['user_id'] ?? 0)
        );
    }

    public function testInFlightTransferBlocksReassignmentUntilCommit(): void
    {
        [$connA, $connB] = $this->connections();
        [$provinceOneId, $provinceTwoId, $oldUserId, $replacementUserId] = $this->seedFixture($connA);

        // Hold the real transfer open: the outer transStart() nests the model's
        // transaction, so its inner transComplete() only decrements the depth
        // without committing. The row lock stays held by an uncommitted
        // transaction, exactly as in a mid-flight production transfer.
        $connB->transStart();
        $transferModel = new ProvinceAdminPrimaryModel($connB);
        $this->assertTrue($transferModel->setPrimary($provinceOneId, $replacementUserId, null));

        // While the transfer is in flight, the reassignment's FOR UPDATE read of
        // the primary rows must block on the uncommitted transfer rather than
        // reading the stale pre-transfer row.
        $connA->query('SET SESSION innodb_lock_wait_timeout = 1');
        $connA->transStart();

        try {
            (new SystemAdminUserService($connA))
                ->reconcileScopePrimaryAssignments($oldUserId, 'provinceadmin', $provinceTwoId, 0);
            $this->fail('Reassignment must block on the in-flight transfer row lock instead of reading stale state');
        } catch (\Throwable $e) {
            // Inside a transaction CI4 returns false instead of throwing, so the
            // timeout surfaces as a chained failure; the connection still carries
            // the InnoDB lock wait timeout (1205) as its last error.
            $error = $connA->error();
            $this->assertSame(
                1205,
                (int) ($error['code'] ?? 0),
                'Expected InnoDB lock wait timeout while the transfer is in flight, got: ' . $e->getMessage()
            );
            $this->assertFailedOnLockingPrimaryRowRead(
                $connA,
                'province_admin_primary',
                'user_id',
                $oldUserId,
                'Province reassignment'
            );
        }

        $connA->transRollback();

        $connB->transComplete();
        $this->assertTrue($connB->transStatus());

        // After the transfer commits, a later reassignment must observe the
        // transferred state: nothing is deleted, the replacement keeps the row,
        // and the old user's primary-scoped permissions are revoked.
        $connC = Database::connect('tests', false);

        try {
            $this->assertPrimaryPermissionsTransferred($connC, self::PROVINCE_PRIMARY_PERMISSIONS, $oldUserId, $replacementUserId);

            $connC->transStart();
            $cleared = (new SystemAdminUserService($connC))
                ->reconcileScopePrimaryAssignments($oldUserId, 'provinceadmin', $provinceTwoId, 0);
            $connC->transComplete();

            $this->assertTrue($connC->transStatus());
            $this->assertSame(['province' => [], 'diocese' => []], $cleared);
            $this->assertSame(
                $replacementUserId,
                (int) ($connC->table('province_admin_primary')->where('province_id', $provinceOneId)->get()->getRowArray()['user_id'] ?? 0)
            );
            $this->assertPrimaryPermissionsHeldBy($connC, self::PROVINCE_PRIMARY_PERMISSIONS, $replacementUserId);
        } finally {
            $connC->close();
        }
    }

    public function testDioceseCommittedTransferIsNotErasedByLaterReassignment(): void
    {
        [$connA, $connB] = $this->connections();
        [$dioceseOneId, $dioceseTwoId, $oldUserId, $replacementUserId] = $this->seedDioceseFixture($connA);

        $transferModel = new DioceseAdminPrimaryModel($connB);
        $this->assertTrue($transferModel->setPrimary($dioceseOneId, $replacementUserId, null));
        $this->assertPrimaryPermissionsTransferred($connA, self::DIOCESE_PRIMARY_PERMISSIONS, $oldUserId, $replacementUserId);

        $connA->transStart();
        $cleared = (new SystemAdminUserService($connA))
            ->reconcileScopePrimaryAssignments($oldUserId, 'dioceseadmin', 0, $dioceseTwoId);
        $connA->transComplete();

        $this->assertTrue($connA->transStatus());
        $this->assertSame(['province' => [], 'diocese' => []], $cleared);
        $this->assertSame(
            $replacementUserId,
            (int) ($connA->table('diocese_admin_primary')->where('diocese_id', $dioceseOneId)->get()->getRowArray()['user_id'] ?? 0)
        );
        $this->assertPrimaryPermissionsTransferred($connA, self::DIOCESE_PRIMARY_PERMISSIONS, $oldUserId, $replacementUserId);
    }

    public function testDioceseLockedReassignmentBlocksConcurrentTransferUntilCommit(): void
    {
        [$connA, $connB] = $this->connections();
        [$dioceseOneId, $dioceseTwoId, $oldUserId, $replacementUserId] = $this->seedDioceseFixture($connA);

        $connA->transStart();
        $cleared = (new SystemAdminUserService($connA))
            ->reconcileScopePrimaryAssignments($oldUserId, 'dioceseadmin', 0, $dioceseTwoId);

        $this->assertSame([$dioceseOneId], $cleared['diocese']);

        $connB->query('SET SESSION innodb_lock_wait_timeout = 1');
        $blockedModel = new DioceseAdminPrimaryModel($connB);
        $this->assertFalse(
            $blockedModel->setPrimary($dioceseOneId, $replacementUserId, null),
            'Concurrent diocesan transfer should block on the reconciliation row lock and fail while that transaction is open'
        );
        $this->assertFailedOnLockingPrimaryRowRead(
            $connB,
            'diocese_admin_primary',
            'diocese_id',
            $dioceseOneId,
            'Concurrent diocesan transfer'
        );

        $connA->transComplete();
        $this->assertTrue($connA->transStatus());

        // A lock-wait timeout can leave the victim connection's transaction in
        // a server-dependent state. Use a fresh connection for the post-commit
        // ordering assertion, mirroring a later request/connection in production.
        $connC = Database::connect('tests', false);
        try {
            $retryModel = new DioceseAdminPrimaryModel($connC);
            $this->assertTrue($retryModel->setPrimary($dioceseOneId, $replacementUserId, null));
        } finally {
            $connC->close();
        }

        $this->assertSame(
            $replacementUserId,
            (int) ($connA->table('diocese_admin_primary')->where('diocese_id', $dioceseOneId)->get()->getRowArray()['user_id'] ?? 0)
        );
        $this->assertPrimaryPermissionsTransferred($connA, self::DIOCESE_PRIMARY_PERMISSIONS, $oldUserId, $replacementUserId);
    }

    public function testDioceseInFlightTransferBlocksReassignmentUntilCommit(): void
    {
        [$connA, $connB] = $this->connections();
        [$dioceseOneId, $dioceseTwoId, $oldUserId, $replacementUserId] = $this->seedDioceseFixture($connA);

        // Hold the real transfer open: the outer transStart() nests the model's
        // transaction, so its inner transComplete() only decrements the depth
        // without committing. The row lock stays held by an uncommitted
        // transaction, exactly as in a mid-flight production transfer.
        $connB->transStart();
        $transferModel = new DioceseAdminPrimaryModel($connB);
        $this->assertTrue($transferModel->setPrimary($dioceseOneId, $replacementUserId, null));

        // While the transfer is in flight, the reassignment's FOR UPDATE read of
        // the primary rows must block on the uncommitted transfer rather than
        // reading the stale pre-transfer row.
        $connA->query('SET SESSION innodb_lock_wait_timeout = 1');
        $connA->transStart();

        try {
            (new SystemAdminUserService($connA))
                ->reconcileScopePrimaryAssignments($oldUserId, 'dioceseadmin', 0, $dioceseTwoId);
            $this->fail('Diocesan reassignment must block on the in-flight transfer row lock instead of reading stale state');
        } catch (\Throwable $e) {
            // Inside a transaction CI4 returns false instead of throwing, so the
            // timeout surfaces as a chained failure; the connection still carries
            // the InnoDB lock wait timeout (1205) as its last error.
            $error = $connA->error();
            $this->assertSame(
                1205,
                (int) ($error['code'] ?? 0),
                'Expected InnoDB lock wait timeout while the diocesan transfer is in flight, got: ' . $e->getMessage()
            );
            $this->assertFailedOnLockingPrimaryRowRead(
                $connA,
                'diocese_admin_primary',
                'user_id',
                $oldUserId,
                'Diocese reassignment'
            );
        }

        $connA->transRollback();

        $connB->transComplete();
        $this->assertTrue($connB->transStatus());

        // After the transfer commits, a later reassignment must observe the
        // transferred state: nothing is deleted, the replacement keeps the row,
        // and the old user's primary-scoped permissions are revoked.
        $connC = Database::connect('tests', false);

        try {
            $this->assertPrimaryPermissionsTransferred($connC, self::DIOCESE_PRIMARY_PERMISSIONS, $oldUserId, $replacementUserId);

            $connC->transStart();
            $cleared = (new SystemAdminUserService($connC))
                ->reconcileScopePrimaryAssignments($oldUserId, 'dioceseadmin', 0, $dioceseTwoId);
            $connC->transComplete();

            $this->assertTrue($connC->transStatus());
            $this->assertSame(['province' => [], 'diocese' => []], $cleared);
            $this->assertSame(
                $replacementUserId,
                (int) ($connC->table('diocese_admin_primary')->where('diocese_id', $dioceseOneId)->get()->getRowArray()['user_id'] ?? 0)
            );
            $this->assertPrimaryPermissionsHeldBy($connC, self::DIOCESE_PRIMARY_PERMISSIONS, $replacementUserId);
        } finally {
            $connC->close();
        }
    }

    private function assertFailedOnLockingPrimaryRowRead(
        BaseConnection $db,
        string $table,
        string $whereColumn,
        int $whereValue,
        string $scenario
    ): void {
        $lastQuery = $db->showLastQuery();
        $tablePattern = preg_quote($db->protectIdentifiers($db->prefixTable($table)), '/');
        $whereColumnPattern = preg_quote($whereColumn, '/');

        $this->assertMatchesRegularExpression(
            '/^SELECT\s+.+\s+FROM\s+' . $tablePattern . '\s+WHERE\s+' . $whereColumnPattern . '\s*=\s*' . $whereValue . '\s+FOR UPDATE$/i',
            $lastQuery,
            $scenario . ' must fail on the primary-table FOR UPDATE read, not on a later write. Last query: ' . $lastQuery
        );
    }

    /**
     * @param list<string> $permissions
     */
    private function assertPrimaryPermissionsTransferred(BaseConnection $db, array $permissions, int $oldUserId, int $replacementUserId): void
    {
        foreach ($permissions as $permission) {
            $this->assertSame(0, $db->table('auth_permissions_users')->where('user_id', $oldUserId)->where('permission', $permission)->countAllResults());
            $this->assertSame(1, $db->table('auth_permissions_users')->where('user_id', $replacementUserId)->where('permission', $permission)->countAllResults());
        }
    }

    /**
     * @param list<string> $permissions
     */
    private function assertPrimaryPermissionsHeldBy(BaseConnection $db, array $permissions, int $userId): void
    {
        foreach ($permissions as $permission) {
            $this->assertSame(1, $db->table('auth_permissions_users')->where('user_id', $userId)->where('permission', $permission)->countAllResults());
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

        if ($this->connA->DBDriver !== 'MySQLi' || ! $this->connA->tableExists('province_admin_primary')) {
            $this->markTestSkipped('Primary-admin concurrency regression requires the migrated MySQL fixture');
        }

        return [$this->connA, $this->connB];
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    private function seedFixture(BaseConnection $db): array
    {
        $token = substr(bin2hex(random_bytes(4)), 0, 7);
        $now = date('Y-m-d H:i:s');

        $provinceIds = [];
        foreach (['A', 'B'] as $suffix) {
            $db->table('province')->insert([
                'name' => 'Concurrency ' . $suffix . ' ' . $token,
                'province_number' => 'PC' . $suffix . $token,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $provinceIds[] = (int) $db->insertID();
        }

        $userIds = [];
        foreach (['old', 'new'] as $suffix) {
            $db->table('users')->insert([
                'username' => substr('pc_' . $suffix . '_' . $token, 0, 30),
                'active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $userIds[] = (int) $db->insertID();
        }

        $this->fixtureIds['provinces'] = array_merge($this->fixtureIds['provinces'], $provinceIds);
        $this->fixtureIds['users'] = array_merge($this->fixtureIds['users'], $userIds);

        $db->table('province_admin_primary')->insert([
            'province_id' => $provinceIds[0],
            'user_id' => $userIds[0],
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        foreach (self::PROVINCE_PRIMARY_PERMISSIONS as $permission) {
            $db->table('auth_permissions_users')->insert([
                'user_id' => $userIds[0],
                'permission' => $permission,
                'created_at' => $now,
            ]);
        }

        return [$provinceIds[0], $provinceIds[1], $userIds[0], $userIds[1]];
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    private function seedDioceseFixture(BaseConnection $db): array
    {
        $token = substr(bin2hex(random_bytes(4)), 0, 7);
        $now = date('Y-m-d H:i:s');

        $db->table('province')->insert([
            'name' => 'Concurrency DioceseParent ' . $token,
            'province_number' => 'PD' . $token,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $provinceId = (int) $db->insertID();

        $dioceseIds = [];
        foreach (['A', 'B'] as $suffix) {
            $db->table('diocese')->insert([
                'province_id' => $provinceId,
                'name' => 'Concurrency Diocese ' . $suffix . ' ' . $token,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $dioceseIds[] = (int) $db->insertID();
        }

        $userIds = [];
        foreach (['old', 'new'] as $suffix) {
            $db->table('users')->insert([
                'username' => substr('dc_' . $suffix . '_' . $token, 0, 30),
                'active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $userIds[] = (int) $db->insertID();
        }

        $this->fixtureIds['provinces'][] = $provinceId;
        $this->fixtureIds['dioceses'] = array_merge($this->fixtureIds['dioceses'], $dioceseIds);
        $this->fixtureIds['users'] = array_merge($this->fixtureIds['users'], $userIds);

        $db->table('diocese_admin_primary')->insert([
            'diocese_id' => $dioceseIds[0],
            'user_id' => $userIds[0],
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        foreach (self::DIOCESE_PRIMARY_PERMISSIONS as $permission) {
            $db->table('auth_permissions_users')->insert([
                'user_id' => $userIds[0],
                'permission' => $permission,
                'created_at' => $now,
            ]);
        }

        return [$dioceseIds[0], $dioceseIds[1], $userIds[0], $userIds[1]];
    }
}
