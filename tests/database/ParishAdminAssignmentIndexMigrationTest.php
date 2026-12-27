<?php

declare(strict_types=1);

use App\Database\Migrations\AddParishAdminAssignmentIndex;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\Database\CanonicalTestSchema;

/**
 * @internal
 */
final class ParishAdminAssignmentIndexMigrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = false;
    protected $refresh = false;

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->db->DBDriver !== 'SQLite3') {
            $this->markTestSkipped('Parish-admin assignment index migration tests run only on SQLite3.');
        }

        CanonicalTestSchema::ensure($this->db);
        CanonicalTestSchema::reset($this->db, 'profile');
        require_once APPPATH . 'Database/Migrations/2026_12_27_000001_AddParishAdminAssignmentIndex.php';
    }

    public function testUpCreatesNamedIndexIdempotentlyAndDownDropsIt(): void
    {
        $migration = new AddParishAdminAssignmentIndex();
        $migration->up();

        $index = $this->indexData();
        $this->assertSame('INDEX', $index->type);
        $this->assertSame(['administrative_parish_id'], $index->fields);

        $migration->up();
        $this->assertSame('idx_profile_administrative_parish_id', $this->indexData()->name);

        $migration->down();
        $this->assertArrayNotHasKey(
            'idx_profile_administrative_parish_id',
            $this->db->getIndexData('profile'),
        );

        $migration->down();
        $this->assertArrayNotHasKey(
            'idx_profile_administrative_parish_id',
            $this->db->getIndexData('profile'),
        );
    }

    private function indexData(): stdClass
    {
        $indexes = $this->db->getIndexData('profile');
        $this->assertArrayHasKey('idx_profile_administrative_parish_id', $indexes);

        return $indexes['idx_profile_administrative_parish_id'];
    }
}
