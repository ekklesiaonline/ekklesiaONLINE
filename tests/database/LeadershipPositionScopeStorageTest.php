<?php

use App\Services\HierarchyService;
use App\Services\LeadershipPositionService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;

/**
 * Scope-storage invariants for leadership_position.
 *
 * The table stores exactly ONE scope id per row: the column matching
 * scope_type is populated and every other scope column stays NULL.
 * Geographic parents (parish -> diocese -> province) are resolved through
 * the canonical hierarchy at query time — they are deliberately NOT
 * denormalized onto the position row, so no backfill may ever populate
 * them.
 *
 * @internal
 */
final class LeadershipPositionScopeStorageTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    private LeadershipPositionService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Services::reset(true);
        $this->ensureTablesExist();
        $this->service = new LeadershipPositionService();
    }

    protected function tearDown(): void
    {
        Services::reset(true);

        parent::tearDown();
    }

    public function testResolveScopeIdsReturnsExactlyOneScopeIdPerScopeType(): void
    {
        $provinceId = $this->insertProvince('Scope Province');
        $dioceseId = $this->insertDiocese('Scope Diocese', $provinceId);
        $parishId = $this->insertParish($dioceseId, 'Scope Parish');
        $deaneryId = $this->insertDeanery($dioceseId, 'Scope Deanery');

        $cases = [
            'parish' => $this->service->resolveScopeIds('parish', $parishId, $dioceseId, $provinceId),
            'deanery' => $this->service->resolveScopeIds('deanery', 0, $dioceseId, $provinceId, $deaneryId),
            'diocese' => $this->service->resolveScopeIds('diocese', 0, $dioceseId, $provinceId),
            'province' => $this->service->resolveScopeIds('province', 0, $dioceseId, $provinceId),
        ];

        foreach ($cases as $scopeType => $scopeIds) {
            self::assertNotNull($scopeIds, "resolveScopeIds returned null for {$scopeType}");
            $populated = array_keys(array_filter($scopeIds, static fn ($v) => $v !== null));
            self::assertSame([$scopeType . '_id'], $populated, "{$scopeType} scope must populate exactly its own id column");
            self::assertGreaterThan(0, (int) $scopeIds[$scopeType . '_id']);
        }
    }

    public function testResolveScopeIdsRejectsInvalidOrMismatchedTargets(): void
    {
        $provinceId = $this->insertProvince('Reject Province');
        $dioceseId = $this->insertDiocese('Reject Diocese', $provinceId);
        $otherDioceseId = $this->insertDiocese('Reject Other Diocese', $provinceId);
        $parishId = $this->insertParish($dioceseId, 'Reject Parish');
        $deaneryId = $this->insertDeanery($dioceseId, 'Reject Deanery');

        self::assertNull($this->service->resolveScopeIds('parish', 0, $dioceseId, $provinceId));
        self::assertNull($this->service->resolveScopeIds('deanery', 0, $dioceseId, $provinceId, null));
        self::assertNull($this->service->resolveScopeIds('deanery', 0, $dioceseId, $provinceId, 0));
        self::assertNull($this->service->resolveScopeIds('deanery', 0, null, $provinceId, $deaneryId));
        // A deanery belonging to a different diocese must not resolve.
        self::assertNull($this->service->resolveScopeIds('deanery', 0, $otherDioceseId, $provinceId, $deaneryId));
        self::assertNull($this->service->resolveScopeIds('diocese', 0, null, $provinceId));
        self::assertNull($this->service->resolveScopeIds('diocese', 0, 0, $provinceId));
        self::assertNull($this->service->resolveScopeIds('province', 0, $dioceseId, null));
        self::assertNull($this->service->resolveScopeIds('province', 0, $dioceseId, 0));
        self::assertNull($this->service->resolveScopeIds('parish,diocese', $parishId, $dioceseId, $provinceId));
        // A parish id is never promoted into diocese/province scope.
        $dioceseScope = $this->service->resolveScopeIds('diocese', $parishId, $dioceseId, $provinceId);
        self::assertSame($dioceseId, (int) $dioceseScope['diocese_id']);
        self::assertNull($dioceseScope['parish_id']);
    }

    public function testCreateStoresOnlyTheMatchingScopeIdForParishOffice(): void
    {
        $provinceId = $this->insertProvince('Store Province');
        $dioceseId = $this->insertDiocese('Store Diocese', $provinceId);
        $parishId = $this->insertParish($dioceseId, 'Store Parish');
        $userId = $this->insertUser('scope.store.parish');

        $scopeIds = $this->service->resolveScopeIds('parish', $parishId, $dioceseId, $provinceId);
        self::assertNotNull($scopeIds);

        $positionId = $this->service->create($scopeIds + $this->layPayload($userId, 'Parish Warden'));
        self::assertNotNull($positionId);

        $row = $this->positionRow($positionId);
        self::assertSame($parishId, (int) $row['parish_id']);
        self::assertNull($row['deanery_id']);
        self::assertNull($row['diocese_id']);
        self::assertNull($row['province_id']);
    }

    public function testCreateStoresOnlyTheMatchingScopeIdForDioceseAndProvinceOffices(): void
    {
        $provinceId = $this->insertProvince('Store Province 2');
        $dioceseId = $this->insertDiocese('Store Diocese 2', $provinceId);
        $userId = $this->insertUser('scope.store.diocese');

        $dioceseScope = $this->service->resolveScopeIds('diocese', 0, $dioceseId, $provinceId);
        self::assertNotNull($dioceseScope);
        $diocesePositionId = $this->service->create($dioceseScope + $this->layPayload($userId, 'Diocesan Officer', 'diocese'));
        self::assertNotNull($diocesePositionId);

        $dioceseRow = $this->positionRow($diocesePositionId);
        self::assertSame($dioceseId, (int) $dioceseRow['diocese_id']);
        self::assertNull($dioceseRow['parish_id']);
        self::assertNull($dioceseRow['deanery_id']);
        self::assertNull($dioceseRow['province_id']);

        $provinceScope = $this->service->resolveScopeIds('province', 0, $dioceseId, $provinceId);
        self::assertNotNull($provinceScope);
        $provincePositionId = $this->service->create($provinceScope + $this->layPayload($userId, 'Province Officer', 'province'));
        self::assertNotNull($provincePositionId);

        $provinceRow = $this->positionRow($provincePositionId);
        self::assertSame($provinceId, (int) $provinceRow['province_id']);
        self::assertNull($provinceRow['parish_id']);
        self::assertNull($provinceRow['deanery_id']);
        self::assertNull($provinceRow['diocese_id']);
    }

    public function testValidPositionPayloadRejectsMultipleOrMismatchedScopeIds(): void
    {
        $base = $this->layPayload(1, 'Warden');

        self::assertTrue($this->service->validPositionPayload(
            ['scope_type' => 'parish', 'parish_id' => 10] + $base
        ));

        // Two positive scope ids are never valid, even when one matches scope_type.
        self::assertFalse($this->service->validPositionPayload(
            ['scope_type' => 'parish', 'parish_id' => 10, 'diocese_id' => 20] + $base
        ));
        self::assertFalse($this->service->validPositionPayload(
            ['scope_type' => 'parish', 'parish_id' => 10, 'deanery_id' => 30] + $base
        ));
        self::assertFalse($this->service->validPositionPayload(
            ['scope_type' => 'diocese', 'diocese_id' => 20, 'province_id' => 40] + $base
        ));
        self::assertFalse($this->service->validPositionPayload(
            ['scope_type' => 'province', 'province_id' => 40, 'parish_id' => 10] + $base
        ));

        // A positive id on a non-matching column fails even alone.
        self::assertFalse($this->service->validPositionPayload(
            ['scope_type' => 'parish', 'diocese_id' => 20] + $base
        ));
        self::assertFalse($this->service->validPositionPayload(
            ['scope_type' => 'diocese', 'parish_id' => 10] + $base
        ));
        self::assertFalse($this->service->validPositionPayload(
            ['scope_type' => 'parish'] + $base
        ));
    }

    public function testCreateRejectsPayloadWithMultipleScopeIds(): void
    {
        $provinceId = $this->insertProvince('Reject Multi Province');
        $dioceseId = $this->insertDiocese('Reject Multi Diocese', $provinceId);
        $parishId = $this->insertParish($dioceseId, 'Reject Multi Parish');
        $userId = $this->insertUser('scope.reject.multi');

        $payload = [
            'scope_type' => 'parish',
            'parish_id' => $parishId,
            'diocese_id' => $dioceseId,
            'province_id' => $provinceId,
        ] + $this->layPayload($userId, 'Sneaky Dual Scope');

        self::assertNull($this->service->create($payload));
        self::assertNull(
            $this->db->table('leadership_position')->where('user_id', $userId)->get()->getRowArray()
        );
    }

    public function testUpdateCannotSmuggleScopeIdChanges(): void
    {
        $provinceId = $this->insertProvince('Update Province');
        $dioceseId = $this->insertDiocese('Update Diocese', $provinceId);
        $parishId = $this->insertParish($dioceseId, 'Update Parish');
        $userId = $this->insertUser('scope.update.user');

        $scopeIds = $this->service->resolveScopeIds('parish', $parishId, $dioceseId, $provinceId);
        self::assertNotNull($scopeIds);
        $positionId = $this->service->create($scopeIds + $this->layPayload($userId, 'Original Title'));
        self::assertNotNull($positionId);

        // Even if a caller tries to move the office to diocese scope via
        // update, scope columns are stripped from the payload and the row
        // keeps its original exclusive scope.
        $updated = $this->service->update($positionId, [
            'title' => 'Renamed Title',
            'scope_type' => 'diocese',
            'diocese_id' => $dioceseId,
            'province_id' => $provinceId,
        ]);
        self::assertTrue($updated);

        $row = $this->positionRow($positionId);
        self::assertSame('parish', $row['scope_type']);
        self::assertSame($parishId, (int) $row['parish_id']);
        self::assertNull($row['diocese_id']);
        self::assertNull($row['province_id']);
        self::assertSame('Renamed Title', $row['title']);
    }

    public function testScopeQueriesKeyOnScopeTypeNotDenormalizedParents(): void
    {
        $provinceId = $this->insertProvince('Query Province');
        $dioceseId = $this->insertDiocese('Query Diocese', $provinceId);
        $parishId = $this->insertParish($dioceseId, 'Query Parish');
        $userId = $this->insertUser('scope.query.user');

        $parishScope = $this->service->resolveScopeIds('parish', $parishId, $dioceseId, $provinceId);
        $dioceseScope = $this->service->resolveScopeIds('diocese', 0, $dioceseId, $provinceId);
        self::assertNotNull($parishScope);
        self::assertNotNull($dioceseScope);

        $parishPositionId = $this->service->create($parishScope + $this->layPayload($userId, 'Parish Office'));
        $diocesePositionId = $this->service->create($dioceseScope + $this->layPayload($userId, 'Diocesan Office', 'diocese'));
        self::assertNotNull($parishPositionId);
        self::assertNotNull($diocesePositionId);

        $model = model('LeadershipPositionModel');

        $diocesePositions = $model->getActivePositionsForScope('diocese', $dioceseId);
        self::assertCount(1, $diocesePositions);
        self::assertSame($diocesePositionId, (int) $diocesePositions[0]['id']);

        $parishPositions = $model->getActivePositionsForScope('parish', $parishId);
        self::assertCount(1, $parishPositions);
        self::assertSame($parishPositionId, (int) $parishPositions[0]['id']);

        // The parish office's diocese is still resolvable — through the
        // canonical parish -> diocese -> province chain, not a stored column.
        self::assertTrue((new HierarchyService())->parishInDiocese($parishId, $dioceseId));
        $parishRow = $this->db->table('parish')->select('diocese_id')->where('id', $parishId)->get()->getRowArray();
        self::assertSame($dioceseId, (int) $parishRow['diocese_id']);
        $dioceseRow = $this->db->table('diocese')->select('province_id')->where('id', $dioceseId)->get()->getRowArray();
        self::assertSame($provinceId, (int) $dioceseRow['province_id']);
    }

    /**
     * @return array<string, mixed>
     */
    private function layPayload(int $userId, string $title, string $scopeType = 'parish'): array
    {
        return [
            'user_id' => $userId,
            'scope_type' => $scopeType,
            'title' => $title,
            'role_code' => 'warden',
            'role_category' => 'lay_staff',
            'clergy_order' => '',
            'active' => 1,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function positionRow(int $positionId): array
    {
        $row = $this->db->table('leadership_position')->where('id', $positionId)->get()->getRowArray();
        self::assertIsArray($row);

        return $row;
    }

    private function insertProvince(string $name): int
    {
        $this->db->table('province')->insert([
            'name' => $name,
            'province_number' => '1',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertDiocese(string $name, int $provinceId): int
    {
        $this->db->table('diocese')->insert([
            'province_id' => $provinceId,
            'name' => $name,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertParish(int $dioceseId, string $name): int
    {
        $this->db->table('parish')->insert([
            'diocese_id' => $dioceseId,
            'name' => $name,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertDeanery(int $dioceseId, string $name): int
    {
        $this->db->table('deanery')->insert([
            'diocese_id' => $dioceseId,
            'name' => $name,
            'active' => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertUser(string $username): int
    {
        $this->db->table('users')->insert([
            'username' => $username,
            'active' => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function ensureTablesExist(): void
    {
        $tables = $this->db->listTables();
        $prefix = $this->db->getPrefix();

        if (! in_array($prefix . 'province', $tables, true)) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'province (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                province_number TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )');
        }

        if (! in_array($prefix . 'diocese', $tables, true)) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'diocese (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                province_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }

        if (! in_array($prefix . 'parish', $tables, true)) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'parish (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                diocese_id INTEGER NULL,
                name TEXT NOT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }

        if (! in_array($prefix . 'deanery', $tables, true)) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'deanery (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                diocese_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                active INTEGER DEFAULT 1,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )');
        }

        if (! in_array($prefix . 'users', $tables, true)) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NULL,
                active INTEGER DEFAULT 1,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }

        if (! in_array($prefix . 'auth_identities', $tables, true)) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'auth_identities (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                type TEXT NOT NULL,
                secret TEXT NULL,
                secret2 TEXT NULL,
                force_reset INTEGER DEFAULT 0,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }

        if (! in_array($prefix . 'profile', $tables, true)) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'profile (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                parish_id INTEGER NULL,
                diocese_id INTEGER NULL,
                province_id INTEGER NULL,
                first_name TEXT NULL,
                last_name TEXT NULL,
                nickname TEXT NULL,
                portal_access TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }

        if (! in_array($prefix . 'leadership_position', $tables, true)) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'leadership_position (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                person_id INTEGER NULL,
                scope_type TEXT NOT NULL,
                parish_id INTEGER NULL,
                deanery_id INTEGER NULL,
                diocese_id INTEGER NULL,
                province_id INTEGER NULL,
                title TEXT NOT NULL,
                role_code TEXT NULL,
                employment_type TEXT NULL,
                role_category TEXT NULL,
                clergy_order TEXT NULL,
                pastoral_in_charge INTEGER NULL,
                active INTEGER DEFAULT 1,
                started_at TEXT NULL,
                ended_at TEXT NULL,
                notes TEXT NULL,
                appointed_by_user_id INTEGER NULL,
                approved_by_user_id INTEGER NULL,
                approved_at TEXT NULL,
                approval_evidence_reference TEXT NULL,
                revoked_at TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )');
        } elseif (! $this->db->fieldExists('deanery_id', 'leadership_position')) {
            // Another suite may have created the legacy minimal table first;
            // the scope contract requires all four scope columns to exist.
            $this->db->query('ALTER TABLE ' . $prefix . 'leadership_position ADD COLUMN deanery_id INTEGER NULL');
        }
    }
}
