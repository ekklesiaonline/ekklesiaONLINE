<?php

declare(strict_types=1);

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\Database\CanonicalTestSchema;

/**
 * Verifies that CanonicalTestSchema registers all *_admin_primary tables and
 * cascades `users` resets to user-keyed tables so reused SQLite auto-increment
 * IDs cannot collide with orphaned rows left by earlier tests.
 *
 * @internal
 */
final class CanonicalTestSchemaResetTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->db->DBDriver !== 'SQLite3') {
            $this->markTestSkipped('CanonicalTestSchema only runs on SQLite3.');
        }

        CanonicalTestSchema::ensure($this->db);
        CanonicalTestSchema::reset($this->db, 'users');
    }

    protected function tearDown(): void
    {
        if ($this->db->DBDriver === 'SQLite3') {
            CanonicalTestSchema::reset($this->db, 'users');
        }

        parent::tearDown();
    }

    public function testPrimaryAdminTablesExistAndResetIndividually(): void
    {
        $now = date('Y-m-d H:i:s');
        $cases = [
            'diocese_admin_primary' => [
                'diocese_id' => 10,
                'user_id'    => 100,
                'created_by' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            'province_admin_primary' => [
                'province_id' => 20,
                'user_id'     => 101,
                'created_by'  => 1,
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
            'system_admin_primary' => [
                'user_id'    => 102,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ];

        foreach ($cases as $table => $row) {
            self::assertTrue($this->db->tableExists($table), "{$table} must be registered in CanonicalTestSchema::SCHEMA");

            $this->db->table($table)->insert($row);
            self::assertSame(1, $this->db->table($table)->countAllResults(), "Expected 1 seeded row in {$table}");

            CanonicalTestSchema::reset($this->db, $table);
            self::assertSame(0, $this->db->table($table)->countAllResults(), "{$table} must be emptied by reset()");
        }
    }

    public function testResettingUsersCascadesToUserDependentTables(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('users')->insert([
            'username'   => 'cascade.seed',
            'active'     => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $userId = (int) $this->db->insertID();
        self::assertSame(1, $userId);

        $dependentRows = [
            'user_person' => [
                'user_id'    => $userId,
                'person_id'  => 50,
                'is_primary' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            'auth_identities' => [
                'user_id'    => $userId,
                'type'       => 'email_password',
                'secret'     => 'cascade.seed@example.test',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            'auth_groups_users' => [
                'user_id'    => $userId,
                'group'      => 'dioceseadmin',
                'created_at' => $now,
            ],
            'auth_permissions_users' => [
                'user_id'    => $userId,
                'permission' => 'leadership_position.manage',
                'created_at' => $now,
            ],
            'parish_admin_primary' => [
                'parish_id'  => 11,
                'user_id'    => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            'diocese_admin_primary' => [
                'diocese_id' => 12,
                'user_id'    => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            'province_admin_primary' => [
                'province_id' => 13,
                'user_id'     => $userId,
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
            'system_admin_primary' => [
                'user_id'    => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ];

        foreach ($dependentRows as $table => $row) {
            $this->db->table($table)->insert($row);
            self::assertSame(1, $this->db->table($table)->countAllResults(), "Expected 1 seeded row in {$table}");
        }

        CanonicalTestSchema::reset($this->db, 'users');

        self::assertSame(0, $this->db->table('users')->countAllResults());
        foreach (array_keys($dependentRows) as $table) {
            self::assertSame(
                0,
                $this->db->table($table)->countAllResults(),
                "Expected {$table} to be cleared when users is reset"
            );
        }

        $this->db->table('users')->insert([
            'username'   => 'cascade.fresh',
            'active'     => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $reusedUserId = (int) $this->db->insertID();
        self::assertSame(1, $reusedUserId);

        self::assertSame(0, $this->db->table('user_person')->where('user_id', $reusedUserId)->countAllResults());
        self::assertSame(0, $this->db->table('parish_admin_primary')->where('user_id', $reusedUserId)->countAllResults());
        self::assertSame(0, $this->db->table('diocese_admin_primary')->where('user_id', $reusedUserId)->countAllResults());
        self::assertSame(0, $this->db->table('province_admin_primary')->where('user_id', $reusedUserId)->countAllResults());
        self::assertSame(0, $this->db->table('system_admin_primary')->where('user_id', $reusedUserId)->countAllResults());
    }
}
