<?php

use App\Commands\SyncUeidDirectory;
use App\Database\Migrations\AlignSusquehannaDioceseReunion;
use App\Services\DirectoryReadinessService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;

/**
 * @internal
 */
final class UeidDirectorySyncTest extends CIUnitTestCase
{
    private BaseConnection $connection;
    private string $tempCsvPath = '';
    private string $lastReportPath = '';

    /** @var list<string> */
    private array $tempFiles = [];

    /** @var list<string> */
    private array $generatedReports = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = \Config\Database::connect('tests', false);
        $parish           = $this->connection->prefixTable('parish');
        $diocese          = $this->connection->prefixTable('diocese');
        $province         = $this->connection->prefixTable('province');

        $this->connection->query("DROP TABLE IF EXISTS {$parish}");
        $this->connection->query("DROP TABLE IF EXISTS {$diocese}");
        $this->connection->query("DROP TABLE IF EXISTS {$province}");

        $this->connection->query("CREATE TABLE {$province} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            province_number TEXT NOT NULL,
            name TEXT NOT NULL,
            sort_order INTEGER NULL,
            created_at TEXT NULL,
            updated_at TEXT NULL
        )");

        $this->connection->query("CREATE TABLE {$diocese} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            province_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            alias_norm TEXT NULL,
            created_at TEXT NULL,
            updated_at TEXT NULL
        )");

        // Intentionally do NOT create `diocese_alias` to mirror fresh Path A/B destinations.
        $this->connection->query("CREATE TABLE {$parish} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            parish_ueid TEXT NULL UNIQUE,
            is_active INTEGER NOT NULL DEFAULT 1,
            diocese_id INTEGER NULL,
            city TEXT NULL,
            state TEXT NULL,
            county TEXT NULL,
            public_token TEXT NOT NULL UNIQUE,
            congregation_type TEXT NOT NULL DEFAULT 'parish',
            created_at TEXT NULL,
            updated_at TEXT NULL,
            deleted_at TEXT NULL
        )");
    }

    protected function tearDown(): void
    {
        if ($this->tempCsvPath !== '' && is_file($this->tempCsvPath)) {
            @unlink($this->tempCsvPath);
        }

        foreach (array_unique($this->tempFiles) as $tempFile) {
            if ($tempFile !== '' && is_file($tempFile)) {
                @unlink($tempFile);
            }
        }

        foreach (array_unique($this->generatedReports) as $reportPath) {
            if ($reportPath !== '' && is_file($reportPath)) {
                @unlink($reportPath);
            }
        }

        $dioceseSetting = $this->connection->prefixTable('diocese_setting');
        $parish         = $this->connection->prefixTable('parish');
        $diocese        = $this->connection->prefixTable('diocese');
        $province       = $this->connection->prefixTable('province');

        $this->connection->query("DROP TABLE IF EXISTS {$dioceseSetting}");
        $this->connection->query("DROP TABLE IF EXISTS {$parish}");
        $this->connection->query("DROP TABLE IF EXISTS {$diocese}");
        $this->connection->query("DROP TABLE IF EXISTS {$province}");
        $this->connection->close();

        Services::reset(true);
        parent::tearDown();
    }

    private function seedCanonicalParentDioceses(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->connection->table('province')->insertBatch([
            ['province_number' => 'II', 'name' => 'New York & New Jersey', 'sort_order' => 2, 'created_at' => $now, 'updated_at' => $now],
            ['province_number' => 'IV', 'name' => 'Sewanee (Southeast)', 'sort_order' => 4, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $provII = (int) $this->connection->table('province')->where('province_number', 'II')->get()->getRowArray()['id'];
        $provIV = (int) $this->connection->table('province')->where('province_number', 'IV')->get()->getRowArray()['id'];

        $this->connection->table('diocese')->insertBatch([
            ['province_id' => $provII, 'name' => 'Convocation of Episcopal Churches in Europe', 'alias_norm' => 'convocation of episcopal churches in europe', 'created_at' => $now, 'updated_at' => $now],
            ['province_id' => $provIV, 'name' => 'Alabama', 'alias_norm' => 'alabama', 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    private function runSyncCommand(array $params): int
    {
        $testConnection = $this->connection;
        $cmd            = new class($testConnection, Services::logger(), Services::commands()) extends SyncUeidDirectory {
            public function __construct(
                private readonly BaseConnection $testDb,
                \Psr\Log\LoggerInterface $logger,
                \CodeIgniter\CLI\Commands $commands,
            ) {
                parent::__construct($logger, $commands);
            }

            protected function getConnection(): BaseConnection
            {
                return $this->testDb;
            }
        };

        $exitCode = (int) $cmd->run($params);
        $this->lastReportPath = $cmd->getLastReportPath();
        if ($this->lastReportPath !== '') {
            $this->generatedReports[] = $this->lastReportPath;
        }

        return $exitCode;
    }

    public function testSyncGeneratesUniqueTokensResolvesEuropeAliasAndIsIdempotent(): void
    {
        $this->seedCanonicalParentDioceses();

        $readiness = new DirectoryReadinessService();
        $this->assertFalse($readiness->isReady($this->connection));

        $this->tempCsvPath = WRITEPATH . 'ueid_test_' . uniqid('', true) . '.csv';
        file_put_contents(
            $this->tempCsvPath,
            implode("\n", [
                'ParishUEID,Diocese,Name,City,State,County',
                '1111-2222,Alabama,"All Saints Episcopal Church",Montgomery,Alabama,Montgomery',
                '1285-3651,"Churches in Europe","American Cathedral of the Holy Trinity",Paris,France,',
            ]) . "\n"
        );

        $exitCode = $this->runSyncCommand([
            'source' => $this->tempCsvPath,
            'apply'  => null,
        ]);
        $this->assertSame(0, $exitCode);

        $rows = $this->connection->table('parish')->orderBy('id', 'ASC')->get()->getResultArray();
        $this->assertCount(2, $rows);
        $this->assertNotSame('', $rows[0]['public_token']);
        $this->assertNotSame('', $rows[1]['public_token']);
        $this->assertNotSame($rows[0]['public_token'], $rows[1]['public_token']);
        $this->assertSame(64, strlen($rows[0]['public_token']));
        $this->assertSame('parish', $rows[0]['congregation_type']);
        $this->assertNotNull($rows[0]['created_at']);
        $this->assertNotNull($rows[0]['updated_at']);

        // Re-running must be idempotent
        $repeatExit = $this->runSyncCommand([
            'source' => $this->tempCsvPath,
            'apply'  => null,
        ]);
        $this->assertSame(0, $repeatExit);
        $this->assertSame(2, $this->connection->table('parish')->countAllResults());

        $this->assertTrue($readiness->isReady($this->connection));
    }

    public function testPreserveInactiveFlagPreventsReactivationWhileAllowingMetadataUpdates(): void
    {
        $this->seedCanonicalParentDioceses();
        $alabamaId = (int) $this->connection->table('diocese')->where('name', 'Alabama')->get()->getRowArray()['id'];

        $this->connection->table('parish')->insert([
            'name'              => 'Closed Mission',
            'parish_ueid'       => '9999-0001',
            'is_active'         => 0,
            'diocese_id'        => $alabamaId,
            'city'              => 'Old City',
            'public_token'      => bin2hex(random_bytes(32)),
            'congregation_type' => 'parish',
            'created_at'        => date('Y-m-d H:i:s'),
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);

        $this->tempCsvPath = WRITEPATH . 'ueid_preserve_' . uniqid('', true) . '.csv';
        file_put_contents(
            $this->tempCsvPath,
            implode("\n", [
                'ParishUEID,Diocese,Name,City,State,County',
                '9999-0001,Alabama,"Closed Mission",New City,Alabama,Montgomery',
            ]) . "\n"
        );

        // With --preserve-inactive, city updates while is_active remains 0
        $exitPreserve = $this->runSyncCommand([
            'source'            => $this->tempCsvPath,
            'apply'             => null,
            'preserve-inactive' => null,
        ]);
        $this->assertSame(0, $exitPreserve);

        $preservedRow = $this->connection->table('parish')->where('parish_ueid', '9999-0001')->get()->getRowArray();
        $this->assertSame(0, (int) $preservedRow['is_active']);
        $this->assertSame('New City', $preservedRow['city']);

        // Without --preserve-inactive, the parish is reactivated (is_active = 1)
        $exitReactivate = $this->runSyncCommand([
            'source' => $this->tempCsvPath,
            'apply'  => null,
        ]);
        $this->assertSame(0, $exitReactivate);

        $reactivatedRow = $this->connection->table('parish')->where('parish_ueid', '9999-0001')->get()->getRowArray();
        $this->assertSame(1, (int) $reactivatedRow['is_active']);
    }

    public function testUnresolvedDioceseReturnsNonZeroExitCode(): void
    {
        $this->seedCanonicalParentDioceses();

        $this->tempCsvPath = WRITEPATH . 'ueid_error_' . uniqid('', true) . '.csv';
        file_put_contents(
            $this->tempCsvPath,
            implode("\n", [
                'ParishUEID,Diocese,Name,City,State,County',
                '2603-1393,"Nonexistent Diocese","Broken Parish",Nowhere,TX,',
            ]) . "\n"
        );

        $exitCode = $this->runSyncCommand([
            'source' => $this->tempCsvPath,
        ]);
        $this->assertSame(1, $exitCode);
    }

    public function testDeactivateMissingDryRunAndApplyListsAffectedParishIdentifiersInReport(): void
    {
        $this->seedCanonicalParentDioceses();
        $alabamaId = (int) $this->connection->table('diocese')->where('name', 'Alabama')->get()->getRowArray()['id'];
        $now       = date('Y-m-d H:i:s');

        $this->connection->table('parish')->insertBatch([
            [
                'name'              => 'Kept Parish',
                'parish_ueid'       => '1111-2222',
                'is_active'         => 1,
                'diocese_id'        => $alabamaId,
                'city'              => 'Montgomery',
                'public_token'      => bin2hex(random_bytes(32)),
                'congregation_type' => 'parish',
                'created_at'        => $now,
                'updated_at'        => $now,
            ],
            [
                'name'              => 'Missing UEID Parish',
                'parish_ueid'       => '8888-7777',
                'is_active'         => 1,
                'diocese_id'        => $alabamaId,
                'city'              => 'Mobile',
                'public_token'      => bin2hex(random_bytes(32)),
                'congregation_type' => 'parish',
                'created_at'        => $now,
                'updated_at'        => $now,
            ],
            [
                'name'              => 'Custom Non-UEID Parish',
                'parish_ueid'       => null,
                'is_active'         => 1,
                'diocese_id'        => $alabamaId,
                'city'              => 'Auburn',
                'public_token'      => bin2hex(random_bytes(32)),
                'congregation_type' => 'parish',
                'created_at'        => $now,
                'updated_at'        => $now,
            ],
        ]);

        $missingRow = $this->connection->table('parish')->where('parish_ueid', '8888-7777')->get()->getRowArray();
        $this->assertIsArray($missingRow);
        $missingId = (int) $missingRow['id'];
        $expectedEntry = sprintf('8888-7777 (Missing UEID Parish) [id=%d]', $missingId);

        $this->tempCsvPath = WRITEPATH . 'ueid_deactivate_' . uniqid('', true) . '.csv';
        file_put_contents(
            $this->tempCsvPath,
            implode("\n", [
                'ParishUEID,Diocese,Name,City,State,County',
                '1111-2222,Alabama,"Kept Parish",Montgomery,Alabama,Montgomery',
            ]) . "\n"
        );

        $dryExit = $this->runSyncCommand([
            'source'             => $this->tempCsvPath,
            'deactivate-missing' => null,
        ]);
        $this->assertSame(0, $dryExit);
        $this->assertFileExists($this->lastReportPath);

        $stillActive = $this->connection->table('parish')->where('id', $missingId)->get()->getRowArray();
        $this->assertSame(1, (int) $stillActive['is_active']);

        $dryReport = (string) file_get_contents($this->lastReportPath);
        $this->assertStringContainsString('- Deactivate Missing: yes', $dryReport);
        $this->assertStringContainsString('- Parishes Deactivated: 1', $dryReport);
        $this->assertStringContainsString('## Parishes Deactivated (1)', $dryReport);
        $this->assertStringContainsString($expectedEntry, $dryReport);
        $this->assertStringNotContainsString('Kept Parish', $dryReport);
        $this->assertStringNotContainsString('Custom Non-UEID Parish', $dryReport);

        $applyExit = $this->runSyncCommand([
            'source'             => $this->tempCsvPath,
            'apply'              => null,
            'deactivate-missing' => null,
        ]);
        $this->assertSame(0, $applyExit);
        $this->assertFileExists($this->lastReportPath);

        $deactivatedRow = $this->connection->table('parish')->where('id', $missingId)->get()->getRowArray();
        $keptRow        = $this->connection->table('parish')->where('parish_ueid', '1111-2222')->get()->getRowArray();
        $customRow      = $this->connection->table('parish')->where('name', 'Custom Non-UEID Parish')->get()->getRowArray();

        $this->assertSame(0, (int) $deactivatedRow['is_active']);
        $this->assertSame(1, (int) $keptRow['is_active']);
        $this->assertSame(1, (int) $customRow['is_active']);

        $applyReport = (string) file_get_contents($this->lastReportPath);
        $this->assertStringContainsString('## Parishes Deactivated (1)', $applyReport);
        $this->assertStringContainsString($expectedEntry, $applyReport);
    }

    public function testSusquehannaReunionMigrationAlignsPredecessorDiocesesAndUnblocksBundledSync(): void
    {
        $now = date('Y-m-d H:i:s');

        $this->connection->table('province')->insert([
            'province_number' => 'III',
            'name'            => 'Province III',
            'sort_order'      => 3,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
        $provIII = (int) $this->connection->table('province')->where('province_number', 'III')->get()->getRowArray()['id'];

        $this->connection->table('diocese')->insertBatch([
            ['province_id' => $provIII, 'name' => 'Bethlehem', 'alias_norm' => 'bethlehem', 'created_at' => $now, 'updated_at' => $now],
            ['province_id' => $provIII, 'name' => 'Central Pennsylvania', 'alias_norm' => 'central pennsylvania', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $bethlehemId  = (int) $this->connection->table('diocese')->where('name', 'Bethlehem')->get()->getRowArray()['id'];
        $centralPaId  = (int) $this->connection->table('diocese')->where('name', 'Central Pennsylvania')->get()->getRowArray()['id'];

        $this->connection->table('parish')->insertBatch([
            [
                'name'              => 'All Saints Church',
                'parish_ueid'       => '7577-1931',
                'is_active'         => 1,
                'diocese_id'        => $centralPaId,
                'city'              => 'Hanover',
                'state'             => 'Pennsylvania',
                'county'            => 'York',
                'public_token'      => bin2hex(random_bytes(32)),
                'congregation_type' => 'parish',
                'created_at'        => $now,
                'updated_at'        => $now,
            ],
            [
                'name'              => 'All Saints Episcopal Church',
                'parish_ueid'       => '2777-3753',
                'is_active'         => 1,
                'diocese_id'        => $bethlehemId,
                'city'              => 'Lehighton',
                'state'             => 'Pennsylvania',
                'county'            => 'Carbon',
                'public_token'      => bin2hex(random_bytes(32)),
                'congregation_type' => 'parish',
                'created_at'        => $now,
                'updated_at'        => $now,
            ],
        ]);

        $hanoverOriginalId   = (int) $this->connection->table('parish')->where('parish_ueid', '7577-1931')->get()->getRowArray()['id'];
        $lehightonOriginalId = (int) $this->connection->table('parish')->where('parish_ueid', '2777-3753')->get()->getRowArray()['id'];

        $dioceseSetting = $this->connection->prefixTable('diocese_setting');
        $this->connection->query("CREATE TABLE IF NOT EXISTS {$dioceseSetting} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            diocese_id INTEGER NOT NULL,
            key TEXT NOT NULL,
            value TEXT NULL,
            UNIQUE(diocese_id, key)
        )");
        $this->connection->table('diocese_setting')->insertBatch([
            ['diocese_id' => $bethlehemId, 'key' => 'email.from_name', 'value' => 'Bethlehem Office'],
            ['diocese_id' => $centralPaId, 'key' => 'email.from_name', 'value' => 'Central PA Office'],
            ['diocese_id' => $bethlehemId, 'key' => 'custom.key', 'value' => 'Keep Me'],
        ]);

        $allBundled = json_decode((string) file_get_contents(ROOTPATH . 'docs/UEID.json'), true, 512, JSON_THROW_ON_ERROR);
        $susquehannaRows = array_values(array_filter(
            $allBundled,
            static fn(array $row): bool => ($row['Diocese'] ?? '') === 'Susquehanna'
        ));
        $this->assertCount(117, $susquehannaRows);

        $susquehannaJsonPath = WRITEPATH . 'ueid_susquehanna_' . uniqid('', true) . '.json';
        $this->tempFiles[]   = $susquehannaJsonPath;
        file_put_contents($susquehannaJsonPath, json_encode($susquehannaRows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        // Before the migration, bundled Susquehanna rows cannot resolve against the two legacy dioceses.
        $preMigrationExit = $this->runSyncCommand(['source' => $susquehannaJsonPath]);
        $this->assertSame(1, $preMigrationExit);

        // Run the migration twice to verify idempotency.
        require_once APPPATH . 'Database/Migrations/2026-11-29-005159_AlignSusquehannaDioceseReunion.php';
        $migration = new AlignSusquehannaDioceseReunion(\Config\Database::forge($this->connection));
        $migration->up();
        $migration->up();

        $susquehannaDiocese = $this->connection->table('diocese')->where('name', 'Susquehanna')->get()->getRowArray();
        $this->assertIsArray($susquehannaDiocese);
        $susquehannaId = (int) $susquehannaDiocese['id'];
        $this->assertSame($provIII, (int) $susquehannaDiocese['province_id']);
        $this->assertSame('susquehanna', $susquehannaDiocese['alias_norm']);

        $this->assertSame(0, $this->connection->table('diocese')->whereIn('id', [$bethlehemId, $centralPaId])->countAllResults());

        $hanoverMoved   = $this->connection->table('parish')->where('parish_ueid', '7577-1931')->get()->getRowArray();
        $lehightonMoved = $this->connection->table('parish')->where('parish_ueid', '2777-3753')->get()->getRowArray();
        $this->assertSame($hanoverOriginalId, (int) $hanoverMoved['id']);
        $this->assertSame($susquehannaId, (int) $hanoverMoved['diocese_id']);
        $this->assertSame($lehightonOriginalId, (int) $lehightonMoved['id']);
        $this->assertSame($susquehannaId, (int) $lehightonMoved['diocese_id']);

        $migratedSettings = $this->connection->table('diocese_setting')->where('diocese_id', $susquehannaId)->get()->getResultArray();
        $this->assertCount(2, $migratedSettings);
        $this->assertSame(0, $this->connection->table('diocese_setting')->whereIn('diocese_id', [$bethlehemId, $centralPaId])->countAllResults());

        // Dry-run and apply with all 117 bundled Susquehanna records must now succeed cleanly.
        $dryExit = $this->runSyncCommand(['source' => $susquehannaJsonPath]);
        $this->assertSame(0, $dryExit);

        $applyExit = $this->runSyncCommand([
            'source'            => $susquehannaJsonPath,
            'apply'             => null,
            'preserve-inactive' => null,
        ]);
        $this->assertSame(0, $applyExit);

        $this->assertSame(117, $this->connection->table('parish')->where('diocese_id', $susquehannaId)->where('is_active', 1)->countAllResults());
        $this->assertSame($hanoverOriginalId, (int) $this->connection->table('parish')->where('parish_ueid', '7577-1931')->get()->getRowArray()['id']);
        $this->assertSame($lehightonOriginalId, (int) $this->connection->table('parish')->where('parish_ueid', '2777-3753')->get()->getRowArray()['id']);
    }

    public function testShippedUeidJsonParsesAndMatchesCsv(): void
    {
        $jsonPath = ROOTPATH . 'docs/UEID.json';
        $csvPath  = ROOTPATH . 'docs/UEID.csv';

        $this->assertFileExists($jsonPath);
        $this->assertFileExists($csvPath);
        $this->assertGreaterThan(0, (int) filesize($jsonPath));
        $this->assertGreaterThan(0, (int) filesize($csvPath));

        $decoded = json_decode((string) file_get_contents($jsonPath), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        $fields   = ['ParishUEID', 'Diocese', 'Name', 'City', 'State', 'County'];
        $jsonRows = [];
        foreach ($decoded as $item) {
            $this->assertIsArray($item);
            $row = [];
            foreach ($fields as $field) {
                $row[$field] = trim((string) ($item[$field] ?? ''));
            }
            $this->assertNotSame('2603-1393', $row['ParishUEID']);
            $jsonRows[] = $row;
        }

        $fh = fopen($csvPath, 'rb');
        $this->assertNotFalse($fh);

        $header = fgetcsv($fh, 0, ',', '"', '');
        $this->assertIsArray($header);
        $indexes = array_flip(array_map(static fn ($col): string => trim((string) $col), $header));
        foreach ($fields as $field) {
            $this->assertArrayHasKey($field, $indexes);
        }

        $csvRows = [];
        while (($line = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            $row = [];
            foreach ($fields as $field) {
                $row[$field] = trim((string) ($line[$indexes[$field]] ?? ''));
            }
            $this->assertNotSame('2603-1393', $row['ParishUEID']);
            $csvRows[] = $row;
        }
        fclose($fh);

        $this->assertGreaterThan(0, count($jsonRows));
        $this->assertSame(count($csvRows), count($jsonRows));
        $this->assertSame($csvRows, $jsonRows);
    }

    public function testSusquehannaReunionReconcilesMisplacedTargetProvinceToProvinceThree(): void
    {
        $now = date('Y-m-d H:i:s');

        $this->connection->table('province')->insertBatch([
            ['province_number' => 'I', 'name' => 'Province I', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['province_number' => 'III', 'name' => 'Province III', 'sort_order' => 3, 'created_at' => $now, 'updated_at' => $now],
        ]);
        $provI   = (int) $this->connection->table('province')->where('province_number', 'I')->get()->getRowArray()['id'];
        $provIII = (int) $this->connection->table('province')->where('province_number', 'III')->get()->getRowArray()['id'];

        $this->connection->table('diocese')->insertBatch([
            ['province_id' => $provI, 'name' => 'Susquehanna', 'alias_norm' => 'susquehanna', 'created_at' => $now, 'updated_at' => $now],
            ['province_id' => $provIII, 'name' => 'Bethlehem', 'alias_norm' => 'bethlehem', 'created_at' => $now, 'updated_at' => $now],
            ['province_id' => $provIII, 'name' => 'Central Pennsylvania', 'alias_norm' => 'central pennsylvania', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $susquehannaId = (int) $this->connection->table('diocese')->where('name', 'Susquehanna')->get()->getRowArray()['id'];
        $bethlehemId   = (int) $this->connection->table('diocese')->where('name', 'Bethlehem')->get()->getRowArray()['id'];
        $centralPaId   = (int) $this->connection->table('diocese')->where('name', 'Central Pennsylvania')->get()->getRowArray()['id'];

        $this->connection->table('parish')->insertBatch([
            [
                'name'              => 'All Saints Church',
                'parish_ueid'       => '7577-1931',
                'is_active'         => 1,
                'diocese_id'        => $centralPaId,
                'city'              => 'Hanover',
                'state'             => 'Pennsylvania',
                'county'            => 'York',
                'public_token'      => bin2hex(random_bytes(32)),
                'congregation_type' => 'parish',
                'created_at'        => $now,
                'updated_at'        => $now,
            ],
            [
                'name'              => 'All Saints Episcopal Church',
                'parish_ueid'       => '2777-3753',
                'is_active'         => 1,
                'diocese_id'        => $bethlehemId,
                'city'              => 'Lehighton',
                'state'             => 'Pennsylvania',
                'county'            => 'Carbon',
                'public_token'      => bin2hex(random_bytes(32)),
                'congregation_type' => 'parish',
                'created_at'        => $now,
                'updated_at'        => $now,
            ],
        ]);

        require_once APPPATH . 'Database/Migrations/2026-11-29-005159_AlignSusquehannaDioceseReunion.php';
        $migration = new AlignSusquehannaDioceseReunion(\Config\Database::forge($this->connection));
        $migration->up();

        $reconciled = $this->connection->table('diocese')->where('id', $susquehannaId)->get()->getRowArray();
        $this->assertIsArray($reconciled);
        $this->assertSame($provIII, (int) $reconciled['province_id']);
        $this->assertSame(0, $this->connection->table('diocese')->whereIn('id', [$bethlehemId, $centralPaId])->countAllResults());
        $this->assertSame(
            $susquehannaId,
            (int) $this->connection->table('parish')->where('parish_ueid', '7577-1931')->get()->getRowArray()['diocese_id']
        );
        $this->assertSame(
            $susquehannaId,
            (int) $this->connection->table('parish')->where('parish_ueid', '2777-3753')->get()->getRowArray()['diocese_id']
        );

        // Also merge a duplicate misplaced Susquehanna row (under Province I) alongside the Province III Susquehanna row.
        $this->connection->table('diocese')->insert([
            'province_id' => $provI,
            'name'        => 'Susquehanna',
            'alias_norm'  => 'susquehanna',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $duplicateSusquehannaId = (int) $this->connection->insertID();
        $this->connection->table('parish')->insert([
            'name'              => 'Misplaced Susquehanna Mission',
            'parish_ueid'       => '9999-0001',
            'is_active'         => 1,
            'diocese_id'        => $duplicateSusquehannaId,
            'city'              => 'Harrisburg',
            'state'             => 'Pennsylvania',
            'county'            => 'Dauphin',
            'public_token'      => bin2hex(random_bytes(32)),
            'congregation_type' => 'mission',
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        $migration->up();

        $this->assertNull($this->connection->table('diocese')->where('id', $duplicateSusquehannaId)->get()->getRowArray());
        $this->assertSame(1, $this->connection->table('diocese')->where('name', 'Susquehanna')->countAllResults());
        $this->assertSame($provIII, (int) $this->connection->table('diocese')->where('id', $susquehannaId)->get()->getRowArray()['province_id']);
        $this->assertSame(
            $susquehannaId,
            (int) $this->connection->table('parish')->where('parish_ueid', '9999-0001')->get()->getRowArray()['diocese_id']
        );
    }

    public function testSusquehannaReunionFailsWhenProvinceThreeIsMissingOrAmbiguous(): void
    {
        $now = date('Y-m-d H:i:s');

        $this->connection->table('province')->insert([
            'province_number' => 'I',
            'name'            => 'Province I',
            'sort_order'      => 1,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
        $provI = (int) $this->connection->table('province')->where('province_number', 'I')->get()->getRowArray()['id'];

        $this->connection->table('diocese')->insertBatch([
            ['province_id' => $provI, 'name' => 'Susquehanna', 'alias_norm' => 'susquehanna', 'created_at' => $now, 'updated_at' => $now],
            ['province_id' => $provI, 'name' => 'Bethlehem', 'alias_norm' => 'bethlehem', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $susquehannaId = (int) $this->connection->table('diocese')->where('name', 'Susquehanna')->get()->getRowArray()['id'];
        $bethlehemId   = (int) $this->connection->table('diocese')->where('name', 'Bethlehem')->get()->getRowArray()['id'];

        $this->connection->table('parish')->insert([
            'name'              => 'All Saints Episcopal Church',
            'parish_ueid'       => '2777-3753',
            'is_active'         => 1,
            'diocese_id'        => $bethlehemId,
            'city'              => 'Lehighton',
            'state'             => 'Pennsylvania',
            'county'            => 'Carbon',
            'public_token'      => bin2hex(random_bytes(32)),
            'congregation_type' => 'parish',
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        require_once APPPATH . 'Database/Migrations/2026-11-29-005159_AlignSusquehannaDioceseReunion.php';
        $migration = new AlignSusquehannaDioceseReunion(\Config\Database::forge($this->connection));

        try {
            $migration->up();
            $this->fail('Expected RuntimeException when Province III is missing.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Province III', $e->getMessage());
            $this->assertStringContainsString('missing', strtolower($e->getMessage()));
        }

        // Neither diocese nor parish was altered when Province III was missing.
        $this->assertSame($provI, (int) $this->connection->table('diocese')->where('id', $susquehannaId)->get()->getRowArray()['province_id']);
        $this->assertSame($bethlehemId, (int) $this->connection->table('parish')->where('parish_ueid', '2777-3753')->get()->getRowArray()['diocese_id']);

        // Case 2: Ambiguous Province III rows.
        $this->connection->table('province')->insertBatch([
            ['province_number' => '3', 'name' => 'Province III', 'sort_order' => 3, 'created_at' => $now, 'updated_at' => $now],
            ['province_number' => 'III', 'name' => 'Mid-Atlantic', 'sort_order' => 3, 'created_at' => $now, 'updated_at' => $now],
        ]);

        try {
            $migration->up();
            $this->fail('Expected RuntimeException when Province III is ambiguous.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Province III', $e->getMessage());
            $this->assertStringContainsString('ambiguous', strtolower($e->getMessage()));
        }

        $this->assertSame($provI, (int) $this->connection->table('diocese')->where('id', $susquehannaId)->get()->getRowArray()['province_id']);
        $this->assertSame($bethlehemId, (int) $this->connection->table('parish')->where('parish_ueid', '2777-3753')->get()->getRowArray()['diocese_id']);
    }

    public function testSusquehannaReunionAbortsWhenPredecessorsHaveConflictingApprovedBishops(): void
    {
        $now = date('Y-m-d H:i:s');

        $this->connection->table('province')->insert([
            'province_number' => 'III',
            'name'            => 'Province III',
            'sort_order'      => 3,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
        $provIII = (int) $this->connection->table('province')->where('province_number', 'III')->get()->getRowArray()['id'];

        $this->connection->table('diocese')->insertBatch([
            ['province_id' => $provIII, 'name' => 'Bethlehem', 'alias_norm' => 'bethlehem', 'created_at' => $now, 'updated_at' => $now],
            ['province_id' => $provIII, 'name' => 'Central Pennsylvania', 'alias_norm' => 'central pennsylvania', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $bethlehemId = (int) $this->connection->table('diocese')->where('name', 'Bethlehem')->get()->getRowArray()['id'];
        $centralPaId = (int) $this->connection->table('diocese')->where('name', 'Central Pennsylvania')->get()->getRowArray()['id'];

        $this->connection->table('parish')->insert([
            'name'              => 'All Saints Episcopal Church',
            'parish_ueid'       => '2777-3753',
            'is_active'         => 1,
            'diocese_id'        => $bethlehemId,
            'city'              => 'Lehighton',
            'state'             => 'Pennsylvania',
            'county'            => 'Carbon',
            'public_token'      => bin2hex(random_bytes(32)),
            'congregation_type' => 'parish',
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        $leadershipTable = $this->connection->prefixTable('leadership_position');
        $this->connection->query("CREATE TABLE IF NOT EXISTS {$leadershipTable} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            scope_type TEXT NOT NULL,
            diocese_id INTEGER NULL,
            role_code TEXT NULL,
            active INTEGER NOT NULL DEFAULT 1,
            started_at TEXT NULL,
            ended_at TEXT NULL,
            approved_at TEXT NULL,
            revoked_at TEXT NULL
        )");

        $this->connection->table('leadership_position')->insertBatch([
            [
                'user_id'     => 101,
                'scope_type'  => 'diocese',
                'diocese_id'  => $bethlehemId,
                'role_code'   => 'diocesan_bishop',
                'active'      => 1,
                'started_at'  => '2024-01-01',
                'ended_at'    => null,
                'approved_at' => $now,
                'revoked_at'  => null,
            ],
            [
                'user_id'     => 102,
                'scope_type'  => 'diocese',
                'diocese_id'  => $centralPaId,
                'role_code'   => 'diocesan_bishop',
                'active'      => 1,
                'started_at'  => '2024-06-01',
                'ended_at'    => null,
                'approved_at' => $now,
                'revoked_at'  => null,
            ],
        ]);
        $bethlehemBishopPosId = (int) $this->connection->table('leadership_position')
            ->where('diocese_id', $bethlehemId)
            ->get()
            ->getRowArray()['id'];
        $centralPaBishopPosId = (int) $this->connection->table('leadership_position')
            ->where('diocese_id', $centralPaId)
            ->get()
            ->getRowArray()['id'];

        $grantTable = $this->connection->prefixTable('clergy_access_grant');
        $this->connection->query("CREATE TABLE IF NOT EXISTS {$grantTable} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            permission TEXT NOT NULL,
            scope_type TEXT NOT NULL,
            scope_id INTEGER NOT NULL,
            source_position_id INTEGER NULL,
            grant_type TEXT NULL,
            revoked_at TEXT NULL
        )");
        $this->connection->table('clergy_access_grant')->insertBatch([
            [
                'user_id'            => 101,
                'permission'         => 'clergy.appointment.manage',
                'scope_type'         => 'diocese',
                'scope_id'           => $bethlehemId,
                'source_position_id' => $bethlehemBishopPosId,
                'grant_type'         => 'office',
                'revoked_at'         => null,
            ],
            [
                'user_id'            => 102,
                'permission'         => 'clergy.appointment.manage',
                'scope_type'         => 'diocese',
                'scope_id'           => $centralPaId,
                'source_position_id' => $centralPaBishopPosId,
                'grant_type'         => 'office',
                'revoked_at'         => null,
            ],
        ]);

        require_once APPPATH . 'Database/Migrations/2026-11-29-005159_AlignSusquehannaDioceseReunion.php';
        $migration = new AlignSusquehannaDioceseReunion(\Config\Database::forge($this->connection));

        try {
            $migration->up();
            $this->fail('Expected RuntimeException when predecessors have conflicting diocesan bishops.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('diocesan_bishop', $e->getMessage());
        }

        // Zero mutations on abort.
        $this->assertNull($this->connection->table('diocese')->where('name', 'Susquehanna')->get()->getRowArray());
        $this->assertSame(2, $this->connection->table('diocese')->whereIn('id', [$bethlehemId, $centralPaId])->countAllResults());
        $this->assertSame($bethlehemId, (int) $this->connection->table('parish')->where('parish_ueid', '2777-3753')->get()->getRowArray()['diocese_id']);
        $this->assertSame(1, $this->connection->table('clergy_access_grant')->where('scope_id', $bethlehemId)->where('revoked_at', null)->countAllResults());
        $this->assertSame(1, $this->connection->table('clergy_access_grant')->where('scope_id', $centralPaId)->where('revoked_at', null)->countAllResults());

        // End Bethlehem's outgoing bishop office + grant and verify reunion now succeeds cleanly.
        $this->connection->table('leadership_position')->where('id', $bethlehemBishopPosId)->update([
            'active'     => 0,
            'ended_at'   => date('Y-m-d', strtotime('-1 day')),
            'revoked_at' => $now,
        ]);
        $this->connection->table('clergy_access_grant')
            ->where('source_position_id', $bethlehemBishopPosId)
            ->update(['revoked_at' => $now]);

        $migration->up();

        $susquehanna = $this->connection->table('diocese')->where('name', 'Susquehanna')->get()->getRowArray();
        $this->assertIsArray($susquehanna);
        $susquehannaId = (int) $susquehanna['id'];
        $this->assertSame($susquehannaId, (int) $this->connection->table('parish')->where('parish_ueid', '2777-3753')->get()->getRowArray()['diocese_id']);
        $this->assertSame(
            1,
            $this->connection->table('leadership_position')
                ->where('diocese_id', $susquehannaId)
                ->where('role_code', 'diocesan_bishop')
                ->where('active', 1)
                ->where('revoked_at', null)
                ->countAllResults()
        );
        $this->assertSame(
            1,
            $this->connection->table('clergy_access_grant')
                ->where('scope_type', 'diocese')
                ->where('scope_id', $susquehannaId)
                ->where('permission', 'clergy.appointment.manage')
                ->where('revoked_at', null)
                ->countAllResults()
        );
    }

    public function testSusquehannaReunionRevokesPrimaryPermissionsFromDisplacedDioceseAdmins(): void
    {
        $now = date('Y-m-d H:i:s');

        $this->connection->table('province')->insert([
            'province_number' => 'III',
            'name'            => 'Province III',
            'sort_order'      => 3,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
        $provIII = (int) $this->connection->table('province')->where('province_number', 'III')->get()->getRowArray()['id'];

        $this->connection->table('diocese')->insertBatch([
            ['province_id' => $provIII, 'name' => 'Bethlehem', 'alias_norm' => 'bethlehem', 'created_at' => $now, 'updated_at' => $now],
            ['province_id' => $provIII, 'name' => 'Central Pennsylvania', 'alias_norm' => 'central pennsylvania', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $bethlehemId = (int) $this->connection->table('diocese')->where('name', 'Bethlehem')->get()->getRowArray()['id'];
        $centralPaId = (int) $this->connection->table('diocese')->where('name', 'Central Pennsylvania')->get()->getRowArray()['id'];

        $primaryTable = $this->connection->prefixTable('diocese_admin_primary');
        $this->connection->query("CREATE TABLE IF NOT EXISTS {$primaryTable} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            diocese_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL
        )");
        $this->connection->table('diocese_admin_primary')->insertBatch([
            ['diocese_id' => $bethlehemId, 'user_id' => 1001],
            ['diocese_id' => $centralPaId, 'user_id' => 1002],
        ]);

        $permsTable = $this->connection->prefixTable('auth_permissions_users');
        $this->connection->query("CREATE TABLE IF NOT EXISTS {$permsTable} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            permission TEXT NOT NULL,
            created_at TEXT NULL
        )");
        $primaryPerms = [
            'diocese.primary',
            'diocese.admin.create',
            'diocese.admin.update',
            'diocese.admin.delete',
            'diocese.admin.reset_password',
        ];
        foreach ([1001, 1002] as $uid) {
            foreach (array_merge(['diocese.admin'], $primaryPerms) as $perm) {
                $this->connection->table('auth_permissions_users')->insert([
                    'user_id'    => $uid,
                    'permission' => $perm,
                    'created_at' => $now,
                ]);
            }
        }

        require_once APPPATH . 'Database/Migrations/2026-11-29-005159_AlignSusquehannaDioceseReunion.php';
        $migration = new AlignSusquehannaDioceseReunion(\Config\Database::forge($this->connection));
        $migration->up();

        $susquehanna = $this->connection->table('diocese')->where('name', 'Susquehanna')->get()->getRowArray();
        $this->assertIsArray($susquehanna);
        $susquehannaId = (int) $susquehanna['id'];

        $keptPrimary = $this->connection->table('diocese_admin_primary')->where('diocese_id', $susquehannaId)->get()->getRowArray();
        $this->assertIsArray($keptPrimary);
        $this->assertSame(1001, (int) $keptPrimary['user_id']);
        $this->assertSame(0, $this->connection->table('diocese_admin_primary')->whereIn('diocese_id', [$bethlehemId, $centralPaId])->countAllResults());

        // Surviving primary retains all 5 primary permissions + diocese.admin.
        $this->assertSame(5, $this->connection->table('auth_permissions_users')->where('user_id', 1001)->whereIn('permission', $primaryPerms)->countAllResults());
        $this->assertSame(1, $this->connection->table('auth_permissions_users')->where('user_id', 1001)->where('permission', 'diocese.admin')->countAllResults());

        // Displaced primary (1002) has primary-scoped Shield permissions revoked while keeping non-primary diocese.admin.
        $this->assertSame(0, $this->connection->table('auth_permissions_users')->where('user_id', 1002)->whereIn('permission', $primaryPerms)->countAllResults());
        $this->assertSame(1, $this->connection->table('auth_permissions_users')->where('user_id', 1002)->where('permission', 'diocese.admin')->countAllResults());
    }

    public function testSusquehannaReunionPrefersEligibleActivePrimaryOverDeactivatedIncumbent(): void
    {
        $now = date('Y-m-d H:i:s');

        $this->connection->table('province')->insertBatch([
            ['province_number' => 'I', 'name' => 'Province I', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['province_number' => 'III', 'name' => 'Province III', 'sort_order' => 3, 'created_at' => $now, 'updated_at' => $now],
        ]);
        $provI   = (int) $this->connection->table('province')->where('province_number', 'I')->get()->getRowArray()['id'];
        $provIII = (int) $this->connection->table('province')->where('province_number', 'III')->get()->getRowArray()['id'];

        $this->connection->table('diocese')->insertBatch([
            ['province_id' => $provIII, 'name' => 'Bethlehem', 'alias_norm' => 'bethlehem', 'created_at' => $now, 'updated_at' => $now],
            ['province_id' => $provIII, 'name' => 'Central Pennsylvania', 'alias_norm' => 'central pennsylvania', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $bethlehemId = (int) $this->connection->table('diocese')->where('name', 'Bethlehem')->get()->getRowArray()['id'];
        $centralPaId = (int) $this->connection->table('diocese')->where('name', 'Central Pennsylvania')->get()->getRowArray()['id'];

        $usersTable = $this->connection->prefixTable('users');
        $this->connection->query("CREATE TABLE IF NOT EXISTS {$usersTable} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NULL,
            status TEXT NULL,
            active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NULL,
            updated_at TEXT NULL,
            deleted_at TEXT NULL
        )");
        $groupsTable = $this->connection->prefixTable('auth_groups_users');
        $this->connection->query("CREATE TABLE IF NOT EXISTS {$groupsTable} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            \"group\" TEXT NOT NULL,
            created_at TEXT NULL
        )");
        $primaryTable = $this->connection->prefixTable('diocese_admin_primary');
        $this->connection->query("CREATE TABLE IF NOT EXISTS {$primaryTable} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            diocese_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            UNIQUE(diocese_id)
        )");
        $permsTable = $this->connection->prefixTable('auth_permissions_users');
        $this->connection->query("CREATE TABLE IF NOT EXISTS {$permsTable} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            permission TEXT NOT NULL,
            created_at TEXT NULL
        )");
        $regTable = $this->connection->prefixTable('user_registration_requests');
        $this->connection->query("CREATE TABLE IF NOT EXISTS {$regTable} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            diocese_id INTEGER NULL,
            status TEXT NULL
        )");

        $this->connection->table('users')->insertBatch([
            ['id' => 1001, 'username' => 'disabled.primary', 'status' => null, 'active' => 0, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null],
            ['id' => 1002, 'username' => 'active.primary', 'status' => null, 'active' => 1, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null],
            ['id' => 1003, 'username' => 'replacement.primary', 'status' => null, 'active' => 1, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null],
            ['id' => 1004, 'username' => 'predecessor.approved', 'status' => null, 'active' => 1, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null],
        ]);
        $this->connection->table('auth_groups_users')->insertBatch([
            ['user_id' => 1001, 'group' => 'dioceseadmin', 'created_at' => $now],
            ['user_id' => 1002, 'group' => 'dioceseadmin', 'created_at' => $now],
            ['user_id' => 1003, 'group' => 'dioceseadmin', 'created_at' => $now],
            ['user_id' => 1004, 'group' => 'dioceseadmin', 'created_at' => $now],
        ]);
        $this->connection->table('diocese_admin_primary')->insertBatch([
            ['diocese_id' => $bethlehemId, 'user_id' => 1001],
            ['diocese_id' => $centralPaId, 'user_id' => 1002],
        ]);
        $primaryPerms = [
            'diocese.primary',
            'diocese.admin.create',
            'diocese.admin.update',
            'diocese.admin.delete',
            'diocese.admin.reset_password',
        ];
        foreach ([1001, 1002, 1003, 1004] as $uid) {
            foreach (array_merge(['diocese.admin'], $primaryPerms) as $perm) {
                $this->connection->table('auth_permissions_users')->insert([
                    'user_id'    => $uid,
                    'permission' => $perm,
                    'created_at' => $now,
                ]);
            }
        }

        require_once APPPATH . 'Database/Migrations/2026-11-29-005159_AlignSusquehannaDioceseReunion.php';
        $migration = new AlignSusquehannaDioceseReunion(\Config\Database::forge($this->connection));
        $migration->up();

        $susquehanna = $this->connection->table('diocese')->where('name', 'Susquehanna')->get()->getRowArray();
        $this->assertIsArray($susquehanna);
        $susquehannaId = (int) $susquehanna['id'];

        // Active Central PA primary (1002) is chosen over lower-ID deactivated Bethlehem primary (1001).
        $kept = $this->connection->table('diocese_admin_primary')->where('diocese_id', $susquehannaId)->get()->getRowArray();
        $this->assertIsArray($kept);
        $this->assertSame(1002, (int) $kept['user_id']);
        $this->assertSame(5, $this->connection->table('auth_permissions_users')->where('user_id', 1002)->whereIn('permission', $primaryPerms)->countAllResults());
        $this->assertSame(0, $this->connection->table('auth_permissions_users')->where('user_id', 1001)->whereIn('permission', $primaryPerms)->countAllResults());

        // Case 2: If existing Susquehanna primary becomes deactivated and a duplicate row brings an active primary, replace it cleanly.
        $this->connection->table('users')->where('id', 1002)->update(['active' => 0]);
        $this->connection->table('diocese')->insert([
            'province_id' => $provI,
            'name'        => 'Susquehanna',
            'alias_norm'  => 'susquehanna',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $dupId = (int) $this->connection->insertID();
        $this->connection->table('diocese_admin_primary')->insert([
            'diocese_id' => $dupId,
            'user_id'    => 1003,
        ]);

        $migration->up();

        $replaced = $this->connection->table('diocese_admin_primary')->where('diocese_id', $susquehannaId)->get()->getRowArray();
        $this->assertIsArray($replaced);
        $this->assertSame(1003, (int) $replaced['user_id']);
        $this->assertSame(1, $this->connection->table('diocese_admin_primary')->countAllResults());
        $this->assertSame(5, $this->connection->table('auth_permissions_users')->where('user_id', 1003)->whereIn('permission', $primaryPerms)->countAllResults());
        $this->assertSame(0, $this->connection->table('auth_permissions_users')->where('user_id', 1002)->whereIn('permission', $primaryPerms)->countAllResults());

        // Case 3: Active Susquehanna incumbent (1003) with a pending_profile registration request retains primary status and grants over an eligible approved predecessor (1004).
        $this->connection->table('user_registration_requests')->insertBatch([
            ['user_id' => 1003, 'diocese_id' => $susquehannaId, 'status' => 'pending_profile'],
            ['user_id' => 1004, 'diocese_id' => null, 'status' => 'approved'],
        ]);
        $this->connection->table('diocese')->insert([
            'province_id' => $provIII,
            'name'        => 'Central Pennsylvania',
            'alias_norm'  => 'central pennsylvania',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $newCentralPaId = (int) $this->connection->insertID();
        $this->connection->table('diocese_admin_primary')->insert([
            'diocese_id' => $newCentralPaId,
            'user_id'    => 1004,
        ]);

        $migration->up();

        $incumbentKept = $this->connection->table('diocese_admin_primary')->where('diocese_id', $susquehannaId)->get()->getRowArray();
        $this->assertIsArray($incumbentKept);
        $this->assertSame(1003, (int) $incumbentKept['user_id']);
        $this->assertSame(1, $this->connection->table('diocese_admin_primary')->countAllResults());
        $this->assertSame(5, $this->connection->table('auth_permissions_users')->where('user_id', 1003)->whereIn('permission', $primaryPerms)->countAllResults());
        $this->assertSame(1, $this->connection->table('auth_permissions_users')->where('user_id', 1003)->where('permission', 'diocese.admin')->countAllResults());
        $this->assertSame(0, $this->connection->table('auth_permissions_users')->where('user_id', 1004)->whereIn('permission', $primaryPerms)->countAllResults());
        $this->assertSame(1, $this->connection->table('auth_permissions_users')->where('user_id', 1004)->where('permission', 'diocese.admin')->countAllResults());
    }

    public function testSusquehannaReunionAlignsPendingRegistrationAndProfileProvinceToProvinceThree(): void
    {
        $now = date('Y-m-d H:i:s');

        $this->connection->table('province')->insertBatch([
            ['province_number' => 'I', 'name' => 'Province I', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['province_number' => 'III', 'name' => 'Province III', 'sort_order' => 3, 'created_at' => $now, 'updated_at' => $now],
        ]);
        $provI   = (int) $this->connection->table('province')->where('province_number', 'I')->get()->getRowArray()['id'];
        $provIII = (int) $this->connection->table('province')->where('province_number', 'III')->get()->getRowArray()['id'];

        $this->connection->table('diocese')->insertBatch([
            ['province_id' => $provI, 'name' => 'Susquehanna', 'alias_norm' => 'susquehanna', 'created_at' => $now, 'updated_at' => $now],
            ['province_id' => $provI, 'name' => 'Maine', 'alias_norm' => 'maine', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $susquehannaId = (int) $this->connection->table('diocese')->where('name', 'Susquehanna')->get()->getRowArray()['id'];
        $maineId       = (int) $this->connection->table('diocese')->where('name', 'Maine')->get()->getRowArray()['id'];

        $this->connection->table('parish')->insertBatch([
            [
                'name'              => 'St. Stephen Parish',
                'parish_ueid'       => '7577-1931',
                'is_active'         => 1,
                'diocese_id'        => $susquehannaId,
                'public_token'      => bin2hex(random_bytes(16)),
                'congregation_type' => 'parish',
                'created_at'        => $now,
                'updated_at'        => $now,
            ],
            [
                'name'              => 'St. Luke Cathedral',
                'parish_ueid'       => '1111-2222',
                'is_active'         => 1,
                'diocese_id'        => $maineId,
                'public_token'      => bin2hex(random_bytes(16)),
                'congregation_type' => 'parish',
                'created_at'        => $now,
                'updated_at'        => $now,
            ],
        ]);
        $susqParishId  = (int) $this->connection->table('parish')->where('parish_ueid', '7577-1931')->get()->getRowArray()['id'];
        $maineParishId = (int) $this->connection->table('parish')->where('parish_ueid', '1111-2222')->get()->getRowArray()['id'];

        $regTable        = $this->connection->prefixTable('user_registration_requests');
        $profileTable    = $this->connection->prefixTable('profile');
        $leadershipTable = $this->connection->prefixTable('leadership_position');
        $groupsTable     = $this->connection->prefixTable('auth_groups_users');
        $provPrimaryTbl  = $this->connection->prefixTable('province_admin_primary');
        $permsTable      = $this->connection->prefixTable('auth_permissions_users');

        $this->connection->query("DROP TABLE IF EXISTS {$regTable}");
        $this->connection->query("DROP TABLE IF EXISTS {$profileTable}");
        $this->connection->query("DROP TABLE IF EXISTS {$leadershipTable}");
        $this->connection->query("DROP TABLE IF EXISTS {$groupsTable}");
        $this->connection->query("DROP TABLE IF EXISTS {$provPrimaryTbl}");
        $this->connection->query("DROP TABLE IF EXISTS {$permsTable}");

        $this->connection->query("CREATE TABLE {$regTable} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            province_id INTEGER NOT NULL,
            diocese_id INTEGER NULL,
            parish_id INTEGER NULL,
            status TEXT NULL,
            updated_at TEXT NULL
        )");
        $this->connection->query("CREATE TABLE {$profileTable} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            province_id INTEGER NULL,
            diocese_id INTEGER NULL,
            parish_id INTEGER NULL,
            updated_at TEXT NULL
        )");
        $this->connection->query("CREATE TABLE {$leadershipTable} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            scope_type TEXT NOT NULL DEFAULT 'diocese',
            province_id INTEGER NULL,
            diocese_id INTEGER NULL,
            role_code TEXT NULL,
            active INTEGER NOT NULL DEFAULT 1,
            approved_at TEXT NULL,
            revoked_at TEXT NULL,
            updated_at TEXT NULL
        )");
        $this->connection->query("CREATE TABLE {$groupsTable} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            \"group\" TEXT NOT NULL,
            created_at TEXT NULL
        )");
        $this->connection->query("CREATE TABLE {$provPrimaryTbl} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            province_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL
        )");
        $this->connection->query("CREATE TABLE {$permsTable} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            permission TEXT NOT NULL,
            created_at TEXT NULL
        )");

        try {
            // Case 1: standalone misplaced Susquehanna under Province I with no predecessors.
            $this->connection->table('auth_groups_users')->insertBatch([
                ['user_id' => 4050, 'group' => 'provinceadmin', 'created_at' => $now],
                ['user_id' => 4051, 'group' => 'provinceadmin', 'created_at' => $now],
                ['user_id' => 4052, 'group' => 'provinceadmin', 'created_at' => $now],
            ]);
            $this->connection->table('province_admin_primary')->insert([
                'province_id' => $provI,
                'user_id'     => 4050,
            ]);
            $this->connection->table('user_registration_requests')->insertBatch([
                [
                    'user_id'     => 4001,
                    'province_id' => $provI,
                    'diocese_id'  => $susquehannaId,
                    'parish_id'   => $susqParishId,
                    'status'      => 'pending_profile',
                    'updated_at'  => $now,
                ],
                [
                    'user_id'     => 4002,
                    'province_id' => $provI,
                    'diocese_id'  => $maineId,
                    'parish_id'   => $maineParishId,
                    'status'      => 'pending_profile',
                    'updated_at'  => $now,
                ],
                [
                    'user_id'     => 4050,
                    'province_id' => $provI,
                    'diocese_id'  => $susquehannaId,
                    'parish_id'   => $susqParishId,
                    'status'      => 'approved',
                    'updated_at'  => $now,
                ],
                [
                    'user_id'     => 4051,
                    'province_id' => $provI,
                    'diocese_id'  => $susquehannaId,
                    'parish_id'   => $susqParishId,
                    'status'      => 'pending_profile',
                    'updated_at'  => $now,
                ],
                [
                    'user_id'     => 4053,
                    'province_id' => $provI,
                    'diocese_id'  => $susquehannaId,
                    'parish_id'   => $susqParishId,
                    'status'      => 'approved',
                    'updated_at'  => $now,
                ],
            ]);
            $this->connection->table('profile')->insertBatch([
                [
                    'user_id'     => 4001,
                    'province_id' => $provI,
                    'diocese_id'  => $susquehannaId,
                    'parish_id'   => $susqParishId,
                    'updated_at'  => $now,
                ],
                [
                    'user_id'     => 4002,
                    'province_id' => $provI,
                    'diocese_id'  => $maineId,
                    'parish_id'   => $maineParishId,
                    'updated_at'  => $now,
                ],
                [
                    'user_id'     => 4050,
                    'province_id' => $provI,
                    'diocese_id'  => $susquehannaId,
                    'parish_id'   => $susqParishId,
                    'updated_at'  => $now,
                ],
                [
                    'user_id'     => 4051,
                    'province_id' => $provI,
                    'diocese_id'  => $susquehannaId,
                    'parish_id'   => $susqParishId,
                    'updated_at'  => $now,
                ],
                [
                    'user_id'     => 4053,
                    'province_id' => $provI,
                    'diocese_id'  => $susquehannaId,
                    'parish_id'   => $susqParishId,
                    'updated_at'  => $now,
                ],
            ]);
            $this->connection->table('leadership_position')->insertBatch([
                [
                    'user_id'     => 4101,
                    'scope_type'  => 'diocese',
                    'province_id' => $provI,
                    'diocese_id'  => $susquehannaId,
                    'role_code'   => 'chancellor',
                    'active'      => 1,
                    'approved_at' => $now,
                    'revoked_at'  => null,
                    'updated_at'  => $now,
                ],
                [
                    'user_id'     => 4102,
                    'scope_type'  => 'diocese',
                    'province_id' => null,
                    'diocese_id'  => $susquehannaId,
                    'role_code'   => 'treasurer',
                    'active'      => 1,
                    'approved_at' => $now,
                    'revoked_at'  => null,
                    'updated_at'  => $now,
                ],
                [
                    'user_id'     => 4103,
                    'scope_type'  => 'province',
                    'province_id' => $provI,
                    'diocese_id'  => $susquehannaId,
                    'role_code'   => 'province_coordinator',
                    'active'      => 1,
                    'approved_at' => $now,
                    'revoked_at'  => null,
                    'updated_at'  => $now,
                ],
            ]);

            require_once APPPATH . 'Database/Migrations/2026-11-29-005159_AlignSusquehannaDioceseReunion.php';
            $migration = new AlignSusquehannaDioceseReunion(\Config\Database::forge($this->connection));
            $migration->up();

            $movedDiocese = $this->connection->table('diocese')->where('id', $susquehannaId)->get()->getRowArray();
            $this->assertSame($provIII, (int) $movedDiocese['province_id']);

            $susqReq = $this->connection->table('user_registration_requests')->where('user_id', 4001)->get()->getRowArray();
            $this->assertSame($provIII, (int) $susqReq['province_id']);
            $this->assertSame($susquehannaId, (int) $susqReq['diocese_id']);

            $susqProfile = $this->connection->table('profile')->where('user_id', 4001)->get()->getRowArray();
            $this->assertSame($provIII, (int) $susqProfile['province_id']);
            $this->assertSame($susquehannaId, (int) $susqProfile['diocese_id']);

            // Province I primary and non-primary admins with a Susquehanna home parish must NOT be promoted to Province III.
            $admin4050Profile = $this->connection->table('profile')->where('user_id', 4050)->get()->getRowArray();
            $this->assertSame($provI, (int) $admin4050Profile['province_id']);
            $this->assertSame($susquehannaId, (int) $admin4050Profile['diocese_id']);

            $admin4051Profile = $this->connection->table('profile')->where('user_id', 4051)->get()->getRowArray();
            $this->assertSame($provI, (int) $admin4051Profile['province_id']);
            $admin4051Req = $this->connection->table('user_registration_requests')->where('user_id', 4051)->get()->getRowArray();
            $this->assertSame($provI, (int) $admin4051Req['province_id']);

            // Approved regular parishioners follow Susquehanna into Province III so Province I scope no longer covers them.
            $approvedProfile = $this->connection->table('profile')->where('user_id', 4053)->get()->getRowArray();
            $this->assertSame($provIII, (int) $approvedProfile['province_id']);
            $this->assertSame($susquehannaId, (int) $approvedProfile['diocese_id']);
            $approvedReq = $this->connection->table('user_registration_requests')->where('user_id', 4053)->get()->getRowArray();
            $this->assertSame($provIII, (int) $approvedReq['province_id']);

            $nonNullPos = $this->connection->table('leadership_position')->where('user_id', 4101)->get()->getRowArray();
            $this->assertSame($provIII, (int) $nonNullPos['province_id']);

            $nullPos = $this->connection->table('leadership_position')->where('user_id', 4102)->get()->getRowArray();
            $this->assertNull($nullPos['province_id']);

            $provPos = $this->connection->table('leadership_position')->where('user_id', 4103)->get()->getRowArray();
            $this->assertSame($provI, (int) $provPos['province_id']);

            // Control Maine rows remain untouched.
            $maineReq = $this->connection->table('user_registration_requests')->where('user_id', 4002)->get()->getRowArray();
            $this->assertSame($provI, (int) $maineReq['province_id']);
            $this->assertSame($maineId, (int) $maineReq['diocese_id']);

            $maineProfile = $this->connection->table('profile')->where('user_id', 4002)->get()->getRowArray();
            $this->assertSame($provI, (int) $maineProfile['province_id']);
            $this->assertSame($maineId, (int) $maineProfile['diocese_id']);

            // Case 2: duplicate Susquehanna under Province I merged into Province III Susquehanna.
            $this->connection->table('diocese')->insert([
                'province_id' => $provI,
                'name'        => 'Susquehanna',
                'alias_norm'  => 'susquehanna',
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
            $dupId = (int) $this->connection->insertID();

            $this->connection->table('parish')->insert([
                'name'              => 'Duplicate Mission',
                'parish_ueid'       => '9999-0002',
                'is_active'         => 1,
                'diocese_id'        => $dupId,
                'public_token'      => bin2hex(random_bytes(16)),
                'congregation_type' => 'mission',
                'created_at'        => $now,
                'updated_at'        => $now,
            ]);
            $dupParishId = (int) $this->connection->insertID();

            $this->connection->table('user_registration_requests')->insert([
                'user_id'     => 4003,
                'province_id' => $provI,
                'diocese_id'  => $dupId,
                'parish_id'   => $dupParishId,
                'status'      => 'pending_profile',
                'updated_at'  => $now,
            ]);
            $this->connection->table('profile')->insertBatch([
                [
                    'user_id'     => 4003,
                    'province_id' => $provI,
                    'diocese_id'  => $dupId,
                    'parish_id'   => $dupParishId,
                    'updated_at'  => $now,
                ],
                [
                    'user_id'     => 4052,
                    'province_id' => $provI,
                    'diocese_id'  => $dupId,
                    'parish_id'   => $dupParishId,
                    'updated_at'  => $now,
                ],
            ]);

            $migration->up();

            $this->assertNull($this->connection->table('diocese')->where('id', $dupId)->get()->getRowArray());

            $mergedReq = $this->connection->table('user_registration_requests')->where('user_id', 4003)->get()->getRowArray();
            $this->assertSame($provIII, (int) $mergedReq['province_id']);
            $this->assertSame($susquehannaId, (int) $mergedReq['diocese_id']);

            $mergedProfile = $this->connection->table('profile')->where('user_id', 4003)->get()->getRowArray();
            $this->assertSame($provIII, (int) $mergedProfile['province_id']);
            $this->assertSame($susquehannaId, (int) $mergedProfile['diocese_id']);

            $mergedAdmin4052Profile = $this->connection->table('profile')->where('user_id', 4052)->get()->getRowArray();
            $this->assertSame($provI, (int) $mergedAdmin4052Profile['province_id']);
            $this->assertSame($susquehannaId, (int) $mergedAdmin4052Profile['diocese_id']);

            // Control Maine rows still untouched after merge.
            $maineReqAfter = $this->connection->table('user_registration_requests')->where('user_id', 4002)->get()->getRowArray();
            $this->assertSame($provI, (int) $maineReqAfter['province_id']);
            $this->assertSame($maineId, (int) $maineReqAfter['diocese_id']);
        } finally {
            $this->connection->query("DROP TABLE IF EXISTS {$regTable}");
            $this->connection->query("DROP TABLE IF EXISTS {$profileTable}");
            $this->connection->query("DROP TABLE IF EXISTS {$leadershipTable}");
            $this->connection->query("DROP TABLE IF EXISTS {$groupsTable}");
            $this->connection->query("DROP TABLE IF EXISTS {$provPrimaryTbl}");
            $this->connection->query("DROP TABLE IF EXISTS {$permsTable}");
        }
    }
}
