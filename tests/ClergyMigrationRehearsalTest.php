<?php

declare(strict_types=1);

namespace Tests;

use App\Database\Migrations\AddDiocesanIntakeAndDeliveryToClergyTransfer;
use App\Database\Migrations\CreateClergyDeaneryFoundation;
use App\Database\Migrations\StageClergyReviewCandidates;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

final class ClergyMigrationRehearsalTest extends CIUnitTestCase
{
    public function testTransferIntakeRollbackProtectsEveryPopulatedColumn(): void
    {
        require_once APPPATH . 'Database/Migrations/2026-12-11-001807_AddDiocesanIntakeAndDeliveryToClergyTransfer.php';
        $columns = [
            'initiated_by_user_id' => 1,
            'initiation_channel' => 'diocesan_office',
            'signified_on' => '2026-12-11',
            'signification_method' => 'email',
            'prepared_by_user_id' => 1,
            'delivered_to_cleric_at' => '2026-12-11 00:00:00',
            'delivered_by_user_id' => 1,
            'delivery_method' => 'email',
            'delivery_reference' => 'receipt',
        ];
        foreach ($columns as $column => $value) {
            $db = $this->transferRollbackDatabase();
            $db->query("CREATE TABLE clergy_transfer (
                id INTEGER PRIMARY KEY, initiated_by_user_id INTEGER,
                initiation_channel TEXT DEFAULT 'cleric_portal', signified_on TEXT,
                signification_method TEXT, prepared_by_user_id INTEGER,
                delivered_to_cleric_at TEXT, delivered_by_user_id INTEGER,
                delivery_method TEXT, delivery_reference TEXT
            )");
            $db->table('clergy_transfer')->insert(['id' => 1, $column => $value]);

            try {
                (new AddDiocesanIntakeAndDeliveryToClergyTransfer(Database::forge($db)))->down();
                self::fail("Rollback should reject populated {$column}");
            } catch (\RuntimeException $exception) {
                self::assertStringContainsString('Cannot discard populated', $exception->getMessage());
            }
            self::assertTrue($db->fieldExists($column, 'clergy_transfer'));
            self::assertEquals($value, $db->table('clergy_transfer')->where('id', 1)->get()->getRow($column));
            $db->close();
        }
    }

    public function testTransferIntakeRollbackHandlesPartialSchema(): void
    {
        require_once APPPATH . 'Database/Migrations/2026-12-11-001807_AddDiocesanIntakeAndDeliveryToClergyTransfer.php';
        $columns = [
            'initiated_by_user_id' => 1,
            'initiation_channel' => 'diocesan_office',
            'signified_on' => '2026-12-11',
            'signification_method' => 'email',
            'prepared_by_user_id' => 1,
            'delivered_to_cleric_at' => '2026-12-11 00:00:00',
            'delivered_by_user_id' => 1,
            'delivery_method' => 'email',
            'delivery_reference' => 'receipt',
        ];
        foreach ($columns as $column => $value) {
            $db = $this->transferRollbackDatabase();
            $db->query('CREATE TABLE clergy_transfer (id INTEGER PRIMARY KEY, '
                . $db->protectIdentifiers($column) . ' TEXT'
                . ($column === 'initiation_channel' ? " DEFAULT 'cleric_portal'" : '') . ')');
            $db->table('clergy_transfer')->insert(['id' => 1, $column => $value]);
            $migration = new AddDiocesanIntakeAndDeliveryToClergyTransfer(Database::forge($db));

            try {
                $migration->down();
                self::fail("Rollback should reject populated {$column} in partial schema");
            } catch (\RuntimeException $exception) {
                self::assertStringContainsString('Cannot discard populated', $exception->getMessage());
            }
            self::assertEquals($value, $db->table('clergy_transfer')->where('id', 1)->get()->getRow($column));
            $db->table('clergy_transfer')->where('id', 1)->update([
                $column => $column === 'initiation_channel' ? 'cleric_portal' : null,
            ]);
            $migration->down();
            self::assertFalse($db->fieldExists($column, 'clergy_transfer'));
            $migration->down();
            self::assertTrue($db->fieldExists('id', 'clergy_transfer'));
            self::assertSame(1, $db->table('clergy_transfer')->countAllResults());
            $db->close();
        }
    }

    public function testTransferIntakeRollbackAllowsDefaultChannel(): void
    {
        require_once APPPATH . 'Database/Migrations/2026-12-11-001807_AddDiocesanIntakeAndDeliveryToClergyTransfer.php';
        $db = $this->transferRollbackDatabase();
        $db->query("CREATE TABLE clergy_transfer (
            id INTEGER PRIMARY KEY, initiated_by_user_id INTEGER,
            initiation_channel TEXT DEFAULT 'cleric_portal', signified_on TEXT,
            signification_method TEXT, prepared_by_user_id INTEGER,
            delivered_to_cleric_at TEXT, delivered_by_user_id INTEGER,
            delivery_method TEXT, delivery_reference TEXT
        )");
        $db->table('clergy_transfer')->insert(['id' => 1]);
        (new AddDiocesanIntakeAndDeliveryToClergyTransfer(Database::forge($db)))->down();
        foreach (['initiated_by_user_id', 'initiation_channel', 'signified_on', 'signification_method',
            'prepared_by_user_id', 'delivered_to_cleric_at', 'delivered_by_user_id',
            'delivery_method', 'delivery_reference'] as $column) {
            self::assertFalse($db->fieldExists($column, 'clergy_transfer'));
        }
        self::assertSame(1, $db->table('clergy_transfer')->countAllResults());
        $db->close();
    }

    private function transferRollbackDatabase(): \CodeIgniter\Database\BaseConnection
    {
        return Database::connect([
            'DSN' => '', 'hostname' => '127.0.0.1', 'username' => '', 'password' => '',
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '',
            'pConnect' => false, 'DBDebug' => true, 'charset' => 'utf8',
        ], false);
    }

    public function testTransferIntakeMySqlRollbackRestoresRequiredPortalUser(): void
    {
        require_once APPPATH . 'Database/Migrations/2026-12-11-001807_AddDiocesanIntakeAndDeliveryToClergyTransfer.php';
        $db = Database::connect('tests', false);
        if ($db->DBDriver !== 'MySQLi') {
            $db->close();
            $this->markTestSkipped('Transfer rollback test requires MySQLi fixture');
        }
        $db->setPrefix('');
        self::assertStringContainsString('upgrade_test', (string) $db->getDatabase());
        self::assertFalse($db->tableExists('clergy_transfer'), 'Rollback fixture requires an unused clergy_transfer table.');

        try {
            foreach ([true, false] as $hasIntakeColumn) {
                $intakeColumn = $hasIntakeColumn
                    ? ", initiation_channel VARCHAR(24) NOT NULL DEFAULT 'cleric_portal'"
                    : '';
                $db->query("CREATE TABLE clergy_transfer (
                    id INT UNSIGNED PRIMARY KEY, user_id INT(11) UNSIGNED NULL{$intakeColumn}
                )");
                $db->resetDataCache();
                $db->table('clergy_transfer')->insert(['id' => 1, 'user_id' => null]);
                $migration = new AddDiocesanIntakeAndDeliveryToClergyTransfer(Database::forge($db));

                try {
                    $migration->down();
                    self::fail('Rollback should reject transfers without portal users');
                } catch (\RuntimeException $exception) {
                    self::assertStringContainsString('without portal users', $exception->getMessage());
                }
                self::assertNull($db->table('clergy_transfer')->where('id', 1)->get()->getRow('user_id'));
                $userColumn = $db->query("SHOW COLUMNS FROM clergy_transfer LIKE 'user_id'")->getRowArray();
                self::assertSame('YES', $userColumn['Null']);
                self::assertSame($hasIntakeColumn, $db->fieldExists('initiation_channel', 'clergy_transfer'));

                $db->table('clergy_transfer')->where('id', 1)->update(['user_id' => 7]);
                $migration->down();
                $userColumn = $db->query("SHOW COLUMNS FROM clergy_transfer LIKE 'user_id'")->getRowArray();
                self::assertSame('NO', $userColumn['Null']);
                self::assertStringContainsString('unsigned', $userColumn['Type']);
                self::assertFalse($db->fieldExists('initiation_channel', 'clergy_transfer'));
                self::assertSame(7, (int) $db->table('clergy_transfer')->where('id', 1)->get()->getRow('user_id'));
                $db->query('DROP TABLE clergy_transfer');
            }
        } finally {
            $db->query('DROP TABLE IF EXISTS clergy_transfer');
            $db->close();
        }
    }

    public function testAdditiveMigrationsStageLegacyEvidenceWithoutPromotion(): void
    {
        require_once APPPATH . 'Database/Migrations/2026-10-02-185843_CreateClergyDeaneryFoundation.php';
        require_once APPPATH . 'Database/Migrations/2026-10-02-185843_StageClergyReviewCandidates.php';
        $db = Database::connect([
            'DSN' => '', 'hostname' => '127.0.0.1', 'username' => '', 'password' => '',
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '',
            'pConnect' => false, 'DBDebug' => true, 'charset' => 'utf8',
        ], false);
        $legacy = [
            'person' => 'id INTEGER PRIMARY KEY',
            'users' => 'id INTEGER PRIMARY KEY, active INTEGER',
            'diocese' => 'id INTEGER PRIMARY KEY',
            'parish' => 'id INTEGER PRIMARY KEY, diocese_id INTEGER',
            'leadership_position' => "id INTEGER PRIMARY KEY, user_id INTEGER, person_id INTEGER, scope_type TEXT DEFAULT 'parish', parish_id INTEGER, diocese_id INTEGER, province_id INTEGER, role_code TEXT, role_category TEXT, clergy_order TEXT, active INTEGER",
            'parish_report' => "id INTEGER PRIMARY KEY, parish_id INTEGER, report_year INTEGER, report_status TEXT DEFAULT 'draft', frozen_snapshot_json TEXT, finalized_by INTEGER, finalized_at TEXT",
            'parish_report_storage' => 'id INTEGER PRIMARY KEY, parish_id INTEGER, report_year INTEGER',
            'auth_permissions_users' => 'id INTEGER PRIMARY KEY, user_id INTEGER, permission TEXT',
            'auth_groups_users' => 'id INTEGER PRIMARY KEY, user_id INTEGER, `group` TEXT',
            'user_person' => 'id INTEGER PRIMARY KEY, user_id INTEGER, person_id INTEGER, is_primary INTEGER',
            'profile' => 'id INTEGER PRIMARY KEY, user_id INTEGER, person_id INTEGER',
        ];
        foreach ($legacy as $table => $fields) {
            $db->query('CREATE TABLE ' . $db->protectIdentifiers($table) . ' (' . $fields . ')');
        }
        $db->table('person')->insert(['id' => 1]);
        $db->table('users')->insert(['id' => 1, 'active' => 1]);
        $db->table('diocese')->insert(['id' => 1]);
        $db->table('parish')->insert(['id' => 1, 'diocese_id' => 1]);
        $db->table('user_person')->insert(['id' => 1, 'user_id' => 1, 'person_id' => 1, 'is_primary' => 1]);
        $db->table('profile')->insert(['id' => 1, 'user_id' => 1, 'person_id' => 1]);
        $db->table('auth_groups_users')->insert(['id' => 1, 'user_id' => 1, 'group' => 'clergy']);
        $db->table('leadership_position')->insert([
            'id' => 1, 'user_id' => 1, 'person_id' => 1, 'scope_type' => 'parish',
            'parish_id' => 1, 'role_code' => 'rector', 'role_category' => 'clergy',
            'clergy_order' => 'priest', 'active' => 1,
        ]);
        $foundation = new CreateClergyDeaneryFoundation(Database::forge($db));
        $foundation->up();
        self::assertTrue($db->tableExists('deanery'));
        self::assertTrue($db->tableExists('parish_report_signature'));
        self::assertContains('deanery_id', array_column(
            $db->query('PRAGMA table_info(leadership_position)')->getResultArray(), 'name'
        ));
        self::assertSame(0, (int) $db->table('leadership_position')->where('id', 1)
            ->get()->getRow('pastoral_in_charge'));
        self::assertNull($db->table('leadership_position')->where('id', 1)->get()->getRow('approved_at'));
        $candidates = new StageClergyReviewCandidates(Database::forge($db));
        $candidates->up();
        $candidates->up();
        self::assertSame(2, $db->table('clergy_transition_candidate')->countAllResults());
        self::assertSame(0, $db->table('clergy_ordination')->countAllResults());
        self::assertSame(0, $db->table('clergy_access_grant')->countAllResults());
        self::assertSame(0, $db->table('auth_permissions_users')->countAllResults());
        self::assertSame('clergy', $db->table('auth_groups_users')->where('user_id', 1)->get()->getRow('group'));
        $candidates->down();
        self::assertSame(0, $db->table('clergy_transition_candidate')->countAllResults());
        $foundation->down();
        self::assertFalse($db->tableExists('deanery'));
        self::assertSame('rector', $db->table('leadership_position')->where('id', 1)->get()->getRow('role_code'));
        $db->close();
    }
}
