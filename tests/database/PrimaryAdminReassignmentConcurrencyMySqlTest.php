<?php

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
    private ?BaseConnection $connA = null;
    private ?BaseConnection $connB = null;

    /** @var array{users: list<int>, provinces: list<int>} */
    private array $fixtureIds = ['users' => [], 'provinces' => []];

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
                }
                foreach ($this->fixtureIds['users'] as $userId) {
                    $db->table('users')->where('id', $userId)->delete();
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

        $primaryPermissions = [
            'province.primary',
            'province.admin.create',
            'province.admin.update',
            'province.admin.delete',
            'province.admin.reset_password',
        ];
        foreach ($primaryPermissions as $permission) {
            $this->assertSame(0, $connA->table('auth_permissions_users')->where('user_id', $oldUserId)->where('permission', $permission)->countAllResults());
            $this->assertSame(1, $connA->table('auth_permissions_users')->where('user_id', $replacementUserId)->where('permission', $permission)->countAllResults());
        }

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
        $db->table('auth_permissions_users')->insert([
            'user_id' => $userIds[0],
            'permission' => 'province.primary',
            'created_at' => $now,
        ]);

        return [$provinceIds[0], $provinceIds[1], $userIds[0], $userIds[1]];
    }
}
