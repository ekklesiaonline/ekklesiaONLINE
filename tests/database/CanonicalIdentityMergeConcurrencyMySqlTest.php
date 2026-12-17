<?php

use App\Services\CanonicalIdentityResolver;
use App\Services\PersonMergeService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

/**
 * MySQL-only regression coverage for person-merge/portal-repair row-lock
 * coordination. SQLite cannot exercise InnoDB locking reads.
 *
 * @internal
 */
final class CanonicalIdentityMergeConcurrencyMySqlTest extends CIUnitTestCase
{
    private ?BaseConnection $connA = null;
    private ?BaseConnection $connB = null;

    /** @var array{users: list<int>, persons: list<int>, parishes: list<int>} */
    private array $fixtureIds = ['users' => [], 'persons' => [], 'parishes' => []];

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
                    $db->table('user_person')->where('user_id', $userId)->delete();
                    $db->table('profile')->where('user_id', $userId)->delete();
                    $db->table('audit_log')->where('user_id', $userId)->delete();
                    $db->table('users')->where('id', $userId)->delete();
                }
                foreach ($this->fixtureIds['persons'] as $personId) {
                    $db->table('person')->where('id', $personId)->delete();
                }
                foreach ($this->fixtureIds['parishes'] as $parishId) {
                    $db->table('audit_log')->where('parish_id', $parishId)->delete();
                    $db->table('parish')->where('id', $parishId)->delete();
                }
            }
        } catch (\Throwable $e) {
            // Cleanup is best-effort; assertions already reported the failure.
        }

        parent::tearDown();
    }

    public function testRepairBlocksBehindInFlightMergeThenUsesMergedTarget(): void
    {
        [$connA, $connB] = $this->connections();
        [$parishId, $userId, $profileId, $sourcePersonId, $targetPersonId] = $this->seedFixture($connA);

        // Hold the merge open: the outer transaction nests the service's own
        // transaction, so its row locks remain held exactly as they are during
        // a mid-flight production merge.
        $connB->transStart();
        $merge = (new PersonMergeService($connB))->merge($sourcePersonId, $targetPersonId, $parishId, $userId);
        $this->assertTrue($merge['ok'], $merge['message'] ?? 'merge failed');

        $connA->query('SET SESSION innodb_lock_wait_timeout = 1');
        $blocked = (new CanonicalIdentityResolver($connA))->repairPortalPersonLinks($profileId, $userId);

        $this->assertSame(0, $blocked, 'Repair must not write a bridge from stale pre-merge state while the merge is in flight.');
        $this->assertStringContainsString('FOR UPDATE', strtoupper((string) $connA->showLastQuery()), 'Repair should fail while acquiring the merge-held row lock.');

        $connA->transRollback();
        $connB->transComplete();
        $this->assertTrue($connB->transStatus());

        $connC = Database::connect('tests', false);
        try {
            $resolved = (new CanonicalIdentityResolver($connC))->repairPortalPersonLinks($profileId, $userId);

            $this->assertSame($targetPersonId, $resolved);
            $this->assertSame(0, $connC->table('user_person')
                ->where('user_id', $userId)
                ->where('person_id', $sourcePersonId)
                ->countAllResults());
            $this->assertSame(1, $connC->table('user_person')
                ->where('user_id', $userId)
                ->where('person_id', $targetPersonId)
                ->countAllResults());
        } finally {
            $connC->close();
        }
    }

    public function testInFlightRepairBlocksMergeThenMergeReparentsRepairedLink(): void
    {
        [$connA, $connB] = $this->connections();
        [$parishId, $userId, $profileId, $sourcePersonId, $targetPersonId] = $this->seedFixture($connA);

        // Keep the repair open through an outer transaction. The resolver's
        // nested transComplete() decrements the depth without committing, so
        // the profile/person locks and the new bridge row remain uncommitted.
        $connA->transStart();
        $resolved = (new CanonicalIdentityResolver($connA))->repairPortalPersonLinks($profileId, $userId);
        $this->assertSame($sourcePersonId, $resolved);

        $connB->query('SET SESSION innodb_lock_wait_timeout = 1');
        $blockedMerge = (new PersonMergeService($connB))->merge($sourcePersonId, $targetPersonId, $parishId, $userId);

        $this->assertFalse($blockedMerge['ok'], 'Merge must wait for the in-flight identity repair instead of missing its new bridge row.');
        $this->assertMatchesRegularExpression('/Lock wait timeout exceeded|Deadlock/', (string) ($blockedMerge['message'] ?? ''));

        $connA->transComplete();
        $this->assertTrue($connA->transStatus());

        $connC = Database::connect('tests', false);
        try {
            $merge = (new PersonMergeService($connC))->merge($sourcePersonId, $targetPersonId, $parishId, $userId);

            $this->assertTrue($merge['ok'], $merge['message'] ?? 'post-commit merge failed');
            $this->assertSame(0, $connC->table('user_person')
                ->where('user_id', $userId)
                ->where('person_id', $sourcePersonId)
                ->countAllResults());
            $this->assertSame(1, $connC->table('user_person')
                ->where('user_id', $userId)
                ->where('person_id', $targetPersonId)
                ->countAllResults());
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

        if ($this->connA->DBDriver !== 'MySQLi'
            || ! $this->connA->tableExists('person')
            || ! $this->connA->tableExists('profile')
            || ! $this->connA->tableExists('user_person')) {
            $this->markTestSkipped('Canonical identity merge concurrency regression requires the migrated MySQL fixture');
        }

        return [$this->connA, $this->connB];
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: int, 4: int}
     */
    private function seedFixture(BaseConnection $db): array
    {
        $token = substr(bin2hex(random_bytes(4)), 0, 7);
        $now = date('Y-m-d H:i:s');

        $db->table('parish')->insert([
            'name' => 'Identity Merge ' . $token,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $parishId = (int) $db->insertID();

        $db->table('users')->insert([
            'username' => substr('im_' . $token, 0, 30),
            'active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $userId = (int) $db->insertID();

        $personIds = [];
        foreach (['Source', 'Target'] as $firstName) {
            $db->table('person')->insert([
                'first_name' => $firstName,
                'last_name' => 'Identity' . $token,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $personIds[] = (int) $db->insertID();
        }

        $db->table('profile')->insert([
            'user_id' => $userId,
            'person_id' => $personIds[0],
            'parish_id' => $parishId,
            'first_name' => 'Source',
            'last_name' => 'Identity' . $token,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $profileId = (int) $db->insertID();

        $this->fixtureIds['users'][] = $userId;
        $this->fixtureIds['persons'] = array_merge($this->fixtureIds['persons'], $personIds);
        $this->fixtureIds['parishes'][] = $parishId;

        return [$parishId, $userId, $profileId, $personIds[0], $personIds[1]];
    }
}
